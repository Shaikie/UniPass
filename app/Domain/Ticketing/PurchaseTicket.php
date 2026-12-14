<?php

namespace App\Domain\Ticketing;

use App\Domain\Checkin\TicketToken;
use App\Domain\Fees\CheckoutFees;
use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Payments\PaymentGateway;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentIntent;
use App\Models\Ticket;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PurchaseTicket
{
    public function __construct(private CheckoutFees $fees, private PaymentGateway $gateway, private PostLedgerTransaction $ledger, private TicketToken $tokens) {}

    public function execute(int $userId, TicketCategory $category, int $quantity, string $idempotencyKey, ?string $holdKey = null, ?string $seatKey = null, ?int $quotedTotal = null): Order
    {
        if ($quantity < 1 || $quantity > $category->per_order_limit) {
            throw new \InvalidArgumentException('Invalid quantity.');
        }

        return DB::transaction(function () use ($userId, $category, $quantity, $idempotencyKey, $holdKey, $seatKey, $quotedTotal) {
            $category = TicketCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
            $event = $category->event;
            $idempotencyKey = hash('sha256', 'ticket:'.($event?->organization_id ?? 0).":$userId:$idempotencyKey");
            $existing = PaymentIntent::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing?->order_id) {
                $order = Order::query()->where('user_id', $userId)->with(['items', 'tickets'])->findOrFail($existing->order_id);
                $item = $order->items->first();
                abort_unless($item && (int) $item->ticket_category_id === (int) $category->id && (int) $item->quantity === $quantity && ($existing->metadata['seat_hold_key'] ?? null) === $seatKey
                    && ($quotedTotal === null || $order->total_minor === $quotedTotal), 409, 'This checkout has already been used for a different order.');

                return $order;
            }
            abort_unless($event && $event->visibility !== 'private' && $event->ends_at->isFuture() && in_array($event->status, ['published', 'registration_open', 'ongoing'], true), 409, 'This event is not accepting ticket purchases.');
            DB::table('reservations')->where('ticket_category_id', $category->id)->where('status', 'held')->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
            $reservation = $holdKey ? DB::table('reservations')->where([
                'hold_key' => $holdKey, 'user_id' => $userId, 'ticket_category_id' => $category->id,
                'quantity' => $quantity, 'status' => 'held',
            ])->where('expires_at', '>', now())->lockForUpdate()->first() : null;
            abort_if($holdKey && ! $reservation, 409, 'Your hold expired or is no longer available.');
            $seat = null;
            $seatHold = null;
            if ($event->eventSeats()->exists()) {
                abort_unless($quantity === 1 && $seatKey && ! $holdKey, 422, 'Choose and hold one seat for this event.');
                $seatHold = DB::table('seat_holds')->where(['event_id' => $event->id, 'user_id' => $userId, 'hold_key' => $seatKey, 'status' => 'held'])->where('expires_at', '>', now())->first();
                abort_unless($seatHold, 409, 'Your seat hold expired or is no longer available.');
                $seat = DB::table('event_seats')->where(['id' => $seatHold->event_seat_id, 'event_id' => $event->id, 'status' => 'available'])->lockForUpdate()->first();
                abort_unless($seat && DB::table('seat_holds')->where('id', $seatHold->id)->where('status', 'held')->where('expires_at', '>', now())->lockForUpdate()->exists(), 409, 'Your seat hold expired or is no longer available.');
            } else {
                abort_if($seatKey, 422, 'This event does not use reserved seats.');
            }

            $held = (int) DB::table('reservations')->where('ticket_category_id', $category->id)->where('status', 'held')->where('expires_at', '>', now())->sum('quantity');
            $held -= $reservation ? (int) $reservation->quantity : 0;
            if (! $category->active || ($category->sales_start && now()->isBefore($category->sales_start)) || ($category->sales_end && now()->isAfter($category->sales_end)) || $category->sold + $held + $quantity > $category->inventory) {
                abort(409, 'Tickets are unavailable.');
            }
            $subtotal = $category->price_minor * $quantity;
            $quote = $this->fees->quote($subtotal, $this->fees->settings((int) $event->organization_id, 'ticket'));
            abort_unless($quotedTotal === null || $quotedTotal === $quote['total_minor'], 409, 'The checkout total changed. Refresh and review the new total.');
            $fee = $quote['fee_minor'];
            $order = Order::create(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'user_id' => $userId, 'public_id' => (string) Str::ulid(), 'status' => 'paid', 'subtotal_minor' => $subtotal, 'fee_minor' => $fee, 'total_minor' => $quote['total_minor'], 'currency' => $category->currency]);
            OrderItem::create(['order_id' => $order->id, 'ticket_category_id' => $category->id, 'quantity' => $quantity, 'unit_price_minor' => $category->price_minor, 'total_minor' => $subtotal]);
            $payment = PaymentIntent::create(['organization_id' => $event->organization_id, 'order_id' => $order->id, 'idempotency_key' => $idempotencyKey, 'provider' => 'sandbox', 'status' => 'pending', 'amount_minor' => $order->total_minor, 'fee_minor' => $fee, 'net_minor' => $quote['net_minor'], 'currency' => $category->currency, 'metadata' => ['seat_hold_key' => $seatKey, 'checkout_quote' => $quote]]);
            $result = $this->gateway->initiate($payment->amount_minor, $payment->currency, $idempotencyKey);
            abort_unless($this->gateway->confirmed($result['reference'], $payment->amount_minor, $payment->currency, $payment->idempotency_key), 503, 'Sandbox payment could not be verified.');
            $payment->update(['provider_reference' => $result['reference'], 'status' => 'confirmed', 'confirmed_at' => now()]);
            $accounts = app(PilotAccounts::class)->forOrganization($event->organization_id, $order->currency);
            if ($payment->net_minor > 0) {
                $this->ledger->execute($event->organization_id, 'Ticket payment '.$order->public_id, $accounts['CASH_CLEARING'], $accounts['ORGANIZER_FUNDS'], $payment->net_minor, $order->currency);
            }
            if ($order->fee_minor > 0) {
                $this->ledger->execute($event->organization_id, 'Platform fee '.$order->public_id, $accounts['CASH_CLEARING'], $accounts['PLATFORM_REVENUE'], $order->fee_minor, $order->currency);
            }
            $category->increment('sold', $quantity);
            if ($reservation) {
                DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'consumed', 'updated_at' => now()]);
            }
            for ($i = 0; $i < $quantity; $i++) {
                $publicId = (string) Str::ulid();
                $ticket = Ticket::create(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'order_id' => $order->id, 'user_id' => $userId, 'public_id' => $publicId, 'secret_hash' => hash('sha256', $this->tokens->issue($publicId)), 'status' => 'valid']);
                if ($seat && $seatHold) {
                    DB::table('event_seats')->where('id', $seat->id)->update(['ticket_id' => $ticket->id, 'status' => 'booked', 'updated_at' => now()]);
                    DB::table('seat_holds')->where('id', $seatHold->id)->update(['status' => 'consumed', 'updated_at' => now()]);
                }
            }

            return $order->fresh(['items', 'tickets']);
        }, 3);
    }
}
