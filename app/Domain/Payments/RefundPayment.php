<?php

namespace App\Domain\Payments;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Contribution;
use App\Models\Order;
use App\Models\OrderItem;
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
            abort_unless((int) ($order->user_id ?? $contribution?->user_id) === $userId, 403);
            abort_unless($payment->amount_minor > 0 && ($expectedAmount === null || $expectedAmount === $payment->amount_minor), 422, 'Only the full amount of a paid order can be requested.');
            abort_if(in_array($payment->status, ['review_required', 'compensated'], true), 409, 'This payment must be handled by finance.');
            $existing = Refund::query()->where('organization_id', $payment->organization_id)->where('payment_intent_id', $payment->id)->latest('id')->first();
            if ($existing) {
                return $existing;
            }
            $this->checkPayment($payment);
            if ($order) {
                abort_if(DB::table('ticket_transfers as x')->join('tickets as t', 't.id', '=', 'x.ticket_id')->where('t.order_id', $order->id)
                    ->where('x.organization_id', $order->organization_id)->where('x.status', 'accepted')->exists(), 409, 'An order with transferred tickets cannot use self-service refunds.');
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

    public function requestLate(int $operator, PaymentIntent $payment, string $reason): Refund
    {
        abort_unless($this->authorization->forOrganization((int) $payment->organization_id, $operator, 'finance.view'), 403);

        return DB::transaction(function () use ($operator, $payment, $reason) {
            $payment = PaymentIntent::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $this->assertLate($payment);
            $existing = Refund::query()->where('organization_id', $payment->organization_id)
                ->where('payment_intent_id', $payment->id)->whereIn('status', ['requested', 'completed'])->latest('id')->first();
            if ($existing) {
                return $existing;
            }
            $refund = Refund::create([
                'organization_id' => $payment->organization_id, 'payment_intent_id' => $payment->id,
                'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
                'status' => 'requested', 'requested_by' => $operator,
            ]);
            $this->audit->record('refund.late_requested', Refund::class, $refund->id, null, [
                'payment_intent_id' => $payment->id, 'amount_minor' => $refund->amount_minor, 'reason' => $reason,
            ], (int) $payment->organization_id);

            return $refund;
        }, 3);
    }

    /** @return array{Order|null, Contribution|null} */
    private function assertLate(PaymentIntent $payment): array
    {
        abort_unless(app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox'
            && $payment->provider === 'sandbox' && $payment->status === 'review_required'
            && $payment->confirmed_at === null && $payment->amount_minor > 0 && $payment->expires_at, 409, 'This is not a late sandbox payment.');
        [$order, $contribution] = $this->linked($payment);
        abort_unless(($order->status ?? $contribution?->status) === 'review_required'
            && (! $order || ! $order->tickets()->exists()), 409, 'This checkout needs manual investigation.');
        $receipt = DB::table('payment_events')->where('payment_intent_id', $payment->id)
            ->where('event_type', 'payment.confirmed')->oldest('id')->value('payload');
        $data = json_decode($receipt ?? '{}', true);
        abort_unless(($data['reference'] ?? null) === $payment->provider_reference
            && ($data['amount_minor'] ?? null) === $payment->amount_minor && ($data['currency'] ?? null) === $payment->currency
            && $this->gateway->confirmed((string) $payment->provider_reference, $payment->amount_minor, $payment->currency, $payment->idempotency_key),
            409, 'A verified payment receipt is required.');

        return [$order, $contribution];
    }

    private function compensateLate(PaymentIntent $payment, int $refundId): void
    {
        [$order, $contribution] = $this->assertLate($payment);
        $reference = $this->gateway->refund((string) $payment->provider_reference, $payment->amount_minor, $payment->currency, $payment->idempotency_key, 'late-refund:'.$refundId);
        abort_unless($reference !== null, 503, 'The sandbox refund could not be confirmed.');
        $order?->update(['status' => 'compensated']);
        $contribution?->update(['status' => 'compensated']);
        // No checkout was fulfilled and no ledger funds were posted for it.
        $payment->update(['status' => 'compensated', 'metadata' => [...($payment->metadata ?? []), 'refund_reference' => $reference]]);
        $this->audit->record('refund.late_compensated', Refund::class, $refundId, ['status' => 'review_required'],
            ['status' => 'compensated', 'payment_intent_id' => $payment->id], (int) $payment->organization_id);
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
                if ($payment->status === 'review_required') {
                    $this->compensateLate($payment, (int) $refund->id);
                } else {
                    $this->apply($payment, (int) $refund->id);
                }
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

    /** @return array{Order|null, Contribution|null} */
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
            foreach (OrderItem::query()->where('order_id', $order->id)->orderBy('ticket_category_id')->get() as $item) {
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
