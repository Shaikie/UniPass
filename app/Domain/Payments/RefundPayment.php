<?php

namespace App\Domain\Payments;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Contribution;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\Refund;
use App\Models\Ticket;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;

final class RefundPayment
{
    public function __construct(
        private PostLedgerTransaction $ledger,
        private PaymentGateway $gateway,
        private OrganizationAuthorization $authorization,
        private AuditRecorder $audit,
    ) {}

    public function request(int $userId, PaymentIntent $payment, ?int $expectedAmount): Refund
    {
        return DB::transaction(function () use ($userId, $payment, $expectedAmount) {
            $payment = PaymentIntent::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            [$order, $contribution] = $this->linked($payment);
            abort_unless((int) ($order?->user_id ?? $contribution?->user_id) === $userId, 403);
            abort_unless($payment->amount_minor > 0 && ($expectedAmount === null || $expectedAmount === $payment->amount_minor), 422, 'Only the full amount of a paid order can be requested.');
            $existing = Refund::query()->where('organization_id', $payment->organization_id)->where('payment_intent_id', $payment->id)->latest('id')->first();
            if ($existing) {
                return $existing;
            }
            $this->checkPayment($payment);
            if ($order) {
                abort_if(Ticket::query()->where('organization_id', $payment->organization_id)->where('order_id', $order->id)->where('status', 'used')->exists(), 409, 'A checked-in ticket cannot be refunded.');
            }
            $refund = Refund::create([
                'organization_id' => $payment->organization_id, 'payment_intent_id' => $payment->id,
                'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
                'status' => 'requested', 'requested_by' => $userId,
            ]);
            $this->audit->record('refund.requested', Refund::class, $refund->id, null, ['amount_minor' => $refund->amount_minor, 'currency' => $refund->currency], (int) $refund->organization_id);

            return $refund;
        }, 3);
    }

    public function decide(int $approver, Refund $request, bool $approve): Refund
    {
        abort_unless($this->authorization->forOrganization((int) $request->organization_id, $approver, 'refunds.decide'), 403);
        abort_if((int) $request->requested_by === $approver, 403, 'Someone else must decide this request.');

        return DB::transaction(function () use ($approver, $request, $approve) {
            $payment = PaymentIntent::query()->where('organization_id', $request->organization_id)->whereKey($request->payment_intent_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::query()->where('organization_id', $payment->organization_id)->whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_if((int) $refund->requested_by === $approver, 403, 'Someone else must decide this request.');
            $next = $approve ? 'completed' : 'rejected';
            if ($refund->status === $next) {
                return $refund;
            }
            abort_unless($refund->status === 'requested', 409, 'This refund request has already been decided.');
            if ($approve) {
                abort_unless($refund->amount_minor === $payment->amount_minor && $refund->currency === $payment->currency, 409, 'The refund no longer matches the payment.');
                $this->apply($payment, (int) $refund->id);
            }
            $refund->update(['status' => $next, 'approved_by' => $approve ? $approver : null, 'decided_at' => now()]);
            $this->audit->record('refund.'.$next, Refund::class, $refund->id, ['status' => 'requested'], ['status' => $next], (int) $refund->organization_id);

            return $refund;
        }, 3);
    }

    private function checkPayment(PaymentIntent $payment): void
    {
        abort_unless($payment->status === 'confirmed' && $payment->provider === 'sandbox', 409, 'Only confirmed sandbox payments can be refunded.');
        abort_unless($this->gateway->confirmed((string) $payment->provider_reference, $payment->amount_minor, $payment->currency, $payment->idempotency_key), 503, 'Sandbox payments are not available.');
    }

    private function linked(PaymentIntent $payment): array
    {
        $order = $payment->order_id ? Order::query()->where('organization_id', $payment->organization_id)->lockForUpdate()->find($payment->order_id) : null;
        $contribution = $payment->contribution_id ? Contribution::query()->where('organization_id', $payment->organization_id)->lockForUpdate()->find($payment->contribution_id) : null;
        abort_unless(($order !== null) !== ($contribution !== null), 409, 'Refunds require a single record for this payment.');

        return [$order, $contribution];
    }

    private function apply(PaymentIntent $payment, int $refundId): void
    {
        $this->checkPayment($payment);
        $providerRefund = $this->gateway->refund((string) $payment->provider_reference, $payment->amount_minor, $payment->currency, $payment->idempotency_key, 'refund:'.$refundId);
        abort_unless($providerRefund !== null, 503, 'The sandbox refund could not be confirmed.');
        [$order, $contribution] = $this->linked($payment);
        if ($order) {
            $tickets = Ticket::query()->where('organization_id', $payment->organization_id)->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            abort_if($tickets->contains(fn ($ticket) => $ticket->status === 'used'), 409, 'A checked-in ticket cannot be refunded.');
            foreach ($order->items()->orderBy('ticket_category_id')->get() as $item) {
                $changed = TicketCategory::query()->whereKey($item->ticket_category_id)->where('event_id', $order->event_id)
                    ->where('sold', '>=', $item->quantity)->decrement('sold', $item->quantity);
                abort_unless($changed === 1, 409, 'Ticket inventory must be reconciled before refund.');
            }
            DB::table('event_seats')->where('event_id', $order->event_id)->whereIn('ticket_id', $tickets->pluck('id'))->update(['ticket_id' => null, 'status' => 'available', 'updated_at' => now()]);
            Ticket::query()->where('organization_id', $payment->organization_id)->where('order_id', $order->id)->where('status', 'valid')->update(['status' => 'cancelled']);
            $order->update(['status' => 'refunded']);
        }
        $contribution?->update(['status' => 'refunded']);

        $accounts = app(PilotAccounts::class)->forOrganization($payment->organization_id, $payment->currency);
        if ($payment->net_minor > 0) {
            $this->ledger->execute($payment->organization_id, 'Refund '.$refundId, $accounts['ORGANIZER_FUNDS'], $accounts['CASH_CLEARING'], $payment->net_minor, $payment->currency);
        }
        if ($payment->fee_minor > 0) {
            $this->ledger->execute($payment->organization_id, 'Refund fee '.$refundId, $accounts['PLATFORM_REVENUE'], $accounts['CASH_CLEARING'], $payment->fee_minor, $payment->currency);
        }
        $payment->update(['status' => 'refunded', 'metadata' => [...($payment->metadata ?? []), 'refund_reference' => $providerRefund]]);
    }
}
