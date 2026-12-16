<?php

namespace App\Domain\Ticketing;

use App\Domain\Payments\PaymentGateway;
use App\Domain\Seating\SeatAllocation;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentIntent;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PurchaseTicket
{
    public function __construct(private TicketPromotions $promotions, private PaymentGateway $gateway, private CompleteTicketPayment $complete, private SeatAllocation $seating) {}

    public function execute(int $userId, TicketCategory $category, int $quantity, string $idempotencyKey, ?string $holdKey = null, ?string $seatKey = null, ?int $quotedTotal = null, ?string $promoCode = null): Order
    {
        if ($quantity < 1 || $quantity > $category->per_order_limit) {
            throw new \InvalidArgumentException('Invalid quantity.');
        }

        $promoCode = $promoCode === null ? null : strtoupper($promoCode);
        abort_if($promoCode !== null && $quotedTotal === null, 422, __('Preview the discounted total first.'));

        return DB::transaction(function () use ($userId, $category, $quantity, $idempotencyKey, $holdKey, $seatKey, $quotedTotal, $promoCode) {
            $category = TicketCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
            $event = Event::query()->find($category->event_id);
            $idempotencyKey = hash('sha256', 'ticket:'.($event->organization_id ?? 0).":$userId:$idempotencyKey");
            $existing = PaymentIntent::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing?->order_id) {
                $order = Order::query()->where('user_id', $userId)->with(['items', 'tickets'])->findOrFail($existing->order_id);
                $item = OrderItem::query()->where('order_id', $order->id)->first();
                abort_unless($item && (int) $item->ticket_category_id === (int) $category->id && (int) $item->quantity === $quantity && ($existing->metadata['seat_hold_key'] ?? null) === $seatKey
                    && (! array_key_exists('reservation_key', $existing->metadata ?? []) || $existing->metadata['reservation_key'] === $holdKey)
                    && ($existing->metadata['promo_code'] ?? null) === $promoCode && ($quotedTotal === null || $order->total_minor === $quotedTotal), 409, __('This checkout has already been used for a different order.'));

                return $order;
            }
            abort_unless($event && $event->visibility !== 'private' && $event->ends_at->isFuture() && in_array($event->status, ['published', 'registration_open', 'ongoing'], true), 409, __('This event is not accepting ticket purchases.'));
            DB::table('reservations')->where('ticket_category_id', $category->id)->whereIn('status', ['held', 'payment_held'])->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
            $reservation = $holdKey ? DB::table('reservations')->where([
                'hold_key' => $holdKey, 'user_id' => $userId, 'ticket_category_id' => $category->id,
                'quantity' => $quantity, 'status' => 'held',
            ])->where('expires_at', '>', now())->lockForUpdate()->first() : null;
            abort_if($holdKey && ! $reservation, 409, __('Your hold expired or is no longer available.'));
            $seats = [];
            if ($event->eventSeats()->exists()) {
                if ($quantity === 1) {
                    abort_unless($seatKey !== null, 422, __('Choose and hold one seat for this event.'));
                    $hold = DB::table('seat_holds')->where(['event_id' => $event->id, 'user_id' => $userId, 'hold_key' => $seatKey,
                        'reservation_id' => $reservation->id ?? null, 'status' => 'held',
                    ])->where('expires_at', '>', now())->first(['id']);
                    abort_unless($hold !== null, 409, __('Use the matching seat and ticket hold.'));
                    $ids = [(int) $hold->id];
                } else {
                    abort_unless($reservation && $seatKey === null, 422, __('Claim a matching group reservation from the waitlist.'));
                    $ids = array_values(DB::table('seat_holds')->where(['event_id' => $event->id, 'user_id' => $userId,
                        'reservation_id' => $reservation->id, 'status' => 'held',
                    ])->where('expires_at', '>', now())->pluck('id')->map(fn ($id) => (int) $id)->all());
                }
                $seats = $this->seating->lock($event->id, $userId, $ids, isset($reservation->id) ? (int) $reservation->id : null);
                abort_unless(count($seats) === $quantity, 409, __('Your seat hold expired or is no longer available.'));
            } else {
                abort_if($seatKey !== null, 422, __('This event does not use reserved seats.'));
                abort_if(! $reservation && TicketWaitlist::active($category->id, $event->organization_id)->exists(), 409, __('This category is serving its waitlist first.'));
            }

            $held = (int) DB::table('reservations')->where('ticket_category_id', $category->id)->whereIn('status', ['held', 'payment_held'])->where('expires_at', '>', now())->sum('quantity');
            $held -= $reservation ? (int) $reservation->quantity : 0;
            if (! $category->active || ($category->sales_start && now()->isBefore($category->sales_start)) || ($category->sales_end && ! now()->isBefore($category->sales_end)) || $category->sold + $held + $quantity > $category->inventory) {
                abort(409, __('Tickets are unavailable.'));
            }
            $quote = $this->promotions->quote($category, $quantity, $promoCode, true);
            $subtotal = $quote['principal_minor'];
            abort_unless($quotedTotal === null || $quotedTotal === $quote['total_minor'], 409, __('The checkout total changed. Refresh and review the new total.'));
            $fee = $quote['fee_minor'];
            $order = Order::create(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'user_id' => $userId, 'public_id' => (string) Str::ulid(), 'status' => 'pending', 'subtotal_minor' => $subtotal, 'fee_minor' => $fee, 'total_minor' => $quote['total_minor'], 'currency' => $category->currency]);
            OrderItem::create(['order_id' => $order->id, 'ticket_category_id' => $category->id, 'quantity' => $quantity, 'unit_price_minor' => $category->price_minor, 'total_minor' => $subtotal]);
            if ($quote['promo_id'] !== null) {
                DB::table('ticket_promo_redemptions')->insert([
                    'ticket_promotion_id' => $quote['promo_id'], 'order_id' => $order->id,
                    'organization_id' => $order->organization_id, 'discount_minor' => $quote['discount_minor'],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $payment = PaymentIntent::create(['organization_id' => $event->organization_id, 'order_id' => $order->id, 'idempotency_key' => $idempotencyKey, 'provider' => 'sandbox', 'status' => 'pending', 'amount_minor' => $order->total_minor, 'fee_minor' => $fee, 'net_minor' => $quote['net_minor'], 'currency' => $category->currency, 'metadata' => ['seat_hold_key' => $seatKey, 'reservation_key' => $holdKey, 'promo_code' => $promoCode, 'checkout_quote' => $quote]]);
            $result = $this->gateway->initiate($payment->amount_minor, $payment->currency, $idempotencyKey);
            if ($order->total_minor > 0 && config('unipass.sandbox_async_tickets') && app()->environment(['local', 'testing'])) {
                $expiry = now()->addMinutes(10)->min($event->ends_at);
                if ($reservation) {
                    DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'consumed', 'updated_at' => now()]);
                }
                $allocation = DB::table('reservations')->insertGetId([
                    'organization_id' => $order->organization_id, 'event_id' => $order->event_id, 'user_id' => $userId,
                    'ticket_category_id' => $category->id, 'status' => 'payment_held', 'quantity' => $quantity,
                    'hold_key' => (string) Str::ulid(), 'expires_at' => $expiry, 'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($seats as $assigned) {
                    DB::table('seat_holds')->where('id', $assigned['hold_id'])->update([
                        'reservation_id' => $allocation, 'hold_key' => (string) Str::ulid(), 'expires_at' => $expiry, 'updated_at' => now(),
                    ]);
                }
                $order->update(['expires_at' => $expiry]);
                $payment->update([
                    'provider_reference' => $result['reference'], 'expires_at' => $expiry,
                    'metadata' => [...($payment->metadata ?? []), 'allocation_id' => $allocation, 'seat_hold_ids' => array_column($seats, 'hold_id')],
                ]);

                return $order->refresh()->load(['items', 'tickets']);
            }
            abort_unless($this->gateway->confirmed($result['reference'], $payment->amount_minor, $payment->currency, $payment->idempotency_key), 503, __('Sandbox payment could not be verified.'));
            $payment->update(['provider_reference' => $result['reference']]);

            return $this->complete->execute($order, $payment, $category, $quantity, $reservation, $seats);
        }, 3);
    }
}
