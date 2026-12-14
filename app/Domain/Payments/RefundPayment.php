<?php

namespace App\Domain\Payments;

use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Models\Contribution;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\Refund;
use App\Models\Ticket;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RefundPayment
{
    public function __construct(private PostLedgerTransaction $ledger, private SandboxGateway $gateway) {}

    public function execute(int $userId, PaymentIntent $payment, int $amountMinor): Refund
    {
        return DB::transaction(function () use ($userId, $payment, $amountMinor) {
            $payment = PaymentIntent::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order = $payment->order_id ? Order::query()->lockForUpdate()->find($payment->order_id) : null;
            $contribution = $payment->contribution_id ? Contribution::query()->lockForUpdate()->find($payment->contribution_id) : null;
            abort_unless((int) ($order?->user_id ?? $contribution?->user_id) === $userId, 403);
            abort_unless($payment->status === 'confirmed' && $payment->provider === 'sandbox', 409, 'Only confirmed sandbox payments can be refunded.');
            abort_unless($amountMinor > 0 && $amountMinor === (int) $payment->amount_minor &&
                ! Refund::query()->where('payment_intent_id', $payment->id)->exists(), 422, 'The sandbox supports a single full refund.');
            abort_unless($this->gateway->verify((string) $payment->provider_reference, $payment->amount_minor, $payment->currency), 503, 'Sandbox payments are not available.');

            if ($order) {
                $tickets = Ticket::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
                abort_if($tickets->contains(fn ($ticket) => $ticket->status === 'used'), 409, 'A checked-in ticket cannot be refunded.');
                foreach ($order->items()->orderBy('ticket_category_id')->get() as $item) {
                    TicketCategory::query()->whereKey($item->ticket_category_id)->decrement('sold', $item->quantity);
                }
                DB::table('event_seats')->whereIn('ticket_id', $tickets->pluck('id'))->update(['ticket_id' => null, 'status' => 'available', 'updated_at' => now()]);
                Ticket::query()->where('order_id', $order->id)->where('status', 'valid')->update(['status' => 'cancelled']);
                $order->update(['status' => 'refunded']);
            }
            $contribution?->update(['status' => 'refunded']);

            $accounts = app(PilotAccounts::class)->forOrganization($payment->organization_id, $payment->currency);
            if ($payment->net_minor > 0) {
                $this->ledger->execute($payment->organization_id, 'Refund '.Str::ulid(), $accounts['ORGANIZER_FUNDS'], $accounts['CASH_CLEARING'], $payment->net_minor, $payment->currency);
            }
            if ($payment->fee_minor > 0) {
                $this->ledger->execute($payment->organization_id, 'Refund fee '.Str::ulid(), $accounts['PLATFORM_REVENUE'], $accounts['CASH_CLEARING'], $payment->fee_minor, $payment->currency);
            }
            $payment->update(['status' => 'refunded']);

            return Refund::create(['organization_id' => $payment->organization_id, 'payment_intent_id' => $payment->id, 'amount_minor' => $amountMinor, 'currency' => $payment->currency, 'status' => 'completed', 'requested_by' => $userId]);
        }, 3);
    }
}
