<?php

namespace App\Domain\Ticketing;

use App\Domain\Checkin\TicketToken;
use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Notifications\EssentialNotices;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\Ticket;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CompleteTicketPayment
{
    public function __construct(private PostLedgerTransaction $ledger, private TicketToken $tokens) {}

    /**
     * Caller must hold the category lock and validate the full allocation.
     *
     * @param  list<array{seat_id:int,hold_id:int}>  $seats
     */
    public function execute(Order $order, PaymentIntent $payment, TicketCategory $category, int $quantity, ?\stdClass $reservation, array $seats): Order
    {
        abort_unless($order->status === 'pending' && $payment->status === 'pending', 409);
        abort_unless($seats === [] || count($seats) === $quantity, 409);
        $payment->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        $order->update(['status' => 'paid']);
        $accounts = app(PilotAccounts::class)->forOrganization($order->organization_id, $order->currency);
        if ($payment->net_minor > 0) {
            $this->ledger->execute($order->organization_id, 'Ticket payment '.$order->public_id, $accounts['CASH_CLEARING'], $accounts['ORGANIZER_FUNDS'], $payment->net_minor, $order->currency);
        }
        if ($order->fee_minor > 0) {
            $this->ledger->execute($order->organization_id, 'Platform fee '.$order->public_id, $accounts['CASH_CLEARING'], $accounts['PLATFORM_REVENUE'], $order->fee_minor, $order->currency);
        }
        $category->increment('sold', $quantity);
        if ($reservation) {
            DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'consumed', 'updated_at' => now()]);
        }
        for ($i = 0; $i < $quantity; $i++) {
            $publicId = (string) Str::ulid();
            $ticket = Ticket::create(['organization_id' => $order->organization_id, 'event_id' => $order->event_id, 'order_id' => $order->id, 'user_id' => $order->user_id, 'public_id' => $publicId, 'secret_hash' => hash('sha256', $this->tokens->issue($publicId)), 'status' => 'valid']);
            if (isset($seats[$i])) {
                DB::table('event_seats')->where('id', $seats[$i]['seat_id'])->update(['ticket_id' => $ticket->id, 'status' => 'booked', 'updated_at' => now()]);
                DB::table('seat_holds')->where('id', $seats[$i]['hold_id'])->update(['status' => 'consumed', 'updated_at' => now()]);
            }
        }

        if ($payment->amount_minor > 0) {
            app(EssentialNotices::class)->receipt($order->user_id, (int) $order->organization_id, 'ticket payment',
                $order->public_id, $payment->amount_minor, $payment->currency);
        }

        return $order->refresh()->load(['items', 'tickets']);
    }
}
