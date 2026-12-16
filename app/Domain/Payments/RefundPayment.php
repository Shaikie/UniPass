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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class RefundPayment
{
    public function __construct(
        private PostLedgerTransaction $ledger,
        private PaymentGateway $gateway,
        private OrganizationAuthorization $authorization,
        private AuditRecorder $audit,
    ) {}

    /** @param list<string> $ticketCodes */
    public function request(int $userId, PaymentIntent $payment, ?int $expectedAmount, ?string $requestKey = null, array $ticketCodes = []): Refund
    {
        sort($ticketCodes, SORT_STRING);

        return DB::transaction(function () use ($userId, $payment, $expectedAmount, $requestKey, $ticketCodes) {
            $payment = PaymentIntent::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            [$order, $contribution] = $this->linked($payment);
            abort_unless((int) ($order->user_id ?? $contribution?->user_id) === $userId, 403);
            abort_if(in_array($payment->status, ['review_required', 'compensated'], true), 409, __('This payment must be handled by finance.'));
            abort_unless($ticketCodes === [] || ($order !== null && $requestKey !== null), 422, __('Selected tickets require an order and an idempotency key.'));
            $previous = $this->refunds($payment);
            $latest = (clone $previous)->latest('id')->first();
            if ($requestKey !== null) {
                $repeat = (clone $previous)->where('request_key', $requestKey)->first();
                if ($repeat) {
                    abort_unless(($repeat->ticket_codes ?? []) === $ticketCodes && ($expectedAmount === null || $repeat->amount_minor === $expectedAmount),
                        409, __('This refund request already used a different amount or selection.'));

                    return $repeat;
                }
            }
            $completed = (int) (clone $previous)->where('status', 'completed')->sum('amount_minor');
            $remaining = $payment->amount_minor - $completed;
            $amount = $expectedAmount ?? $remaining;
            $wholeOnly = $order !== null && $ticketCodes === [];
            if ($wholeOnly) {
                abort_if($completed > 0 && $remaining > 0, 422, __('Select the remaining tickets to request another refund.'));
                abort_unless($expectedAmount === null || $expectedAmount === $payment->amount_minor, 422, __('Only the full amount can be requested for tickets.'));
            }
            abort_if($requestKey !== null && $latest?->status === 'requested', 409, __('A refund request is already being handled.'));
            if ($latest && $ticketCodes === [] && ($latest->status === 'requested' || $remaining === 0 || ($requestKey === null && $wholeOnly))) {
                abort_unless(empty($latest->ticket_codes) && ($expectedAmount === null || $latest->amount_minor === $expectedAmount),
                    409, __('A different refund amount or selection is already being handled.'));

                return $latest;
            }
            if ($order && $ticketCodes !== []) {
                $amount = $this->selection($payment, $order, $ticketCodes, $completed)[2];
                abort_unless($expectedAmount === null || $amount === $expectedAmount, 409, __('The refund no longer matches the selected tickets.'));
            }
            abort_unless($amount > 0 && $amount <= $remaining, 422, __('The refund amount exceeds the refundable balance.'));
            abort_unless($requestKey !== null || ($amount === $payment->amount_minor && $completed === 0), 422, __('An idempotency key is required for a partial refund.'));
            $this->checkPayment($payment);
            if ($order) {
                abort_if(DB::table('ticket_transfers as x')->join('tickets as t', 't.id', '=', 'x.ticket_id')->where('t.order_id', $order->id)
                    ->where('x.organization_id', $order->organization_id)->where('x.status', 'accepted')->exists(), 409, __('An order with transferred tickets cannot use self-service refunds.'));
                abort_if($ticketCodes === [] && Ticket::query()->where('organization_id', $payment->organization_id)->where('order_id', $order->id)->where('status', 'used')->exists(), 409, __('A checked-in ticket cannot be refunded.'));
            }
            $refund = Refund::create([
                'organization_id' => $payment->organization_id, 'payment_intent_id' => $payment->id,
                'amount_minor' => $amount, 'currency' => $payment->currency,
                'status' => 'requested', 'requested_by' => $userId, 'request_key' => $requestKey, 'ticket_codes' => $ticketCodes ?: null,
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
            && $payment->confirmed_at === null && $payment->amount_minor > 0 && $payment->expires_at, 409, __('This is not a late sandbox payment.'));
        [$order, $contribution] = $this->linked($payment);
        abort_unless(($order->status ?? $contribution?->status) === 'review_required'
            && (! $order || ! $order->tickets()->exists()), 409, __('This checkout needs manual investigation.'));
        $receipt = DB::table('payment_events')->where('payment_intent_id', $payment->id)
            ->where('event_type', 'payment.confirmed')->oldest('id')->value('payload');
        $data = json_decode($receipt ?? '{}', true);
        abort_unless(($data['reference'] ?? null) === $payment->provider_reference
            && ($data['amount_minor'] ?? null) === $payment->amount_minor && ($data['currency'] ?? null) === $payment->currency
            && $this->gateway->confirmed((string) $payment->provider_reference, $payment->amount_minor, $payment->currency, $payment->idempotency_key),
            409, __('A verified payment receipt is required.'));

        return [$order, $contribution];
    }

    private function compensateLate(PaymentIntent $payment, int $refundId): void
    {
        [$order, $contribution] = $this->assertLate($payment);
        $reference = $this->gateway->refund((string) $payment->provider_reference, $payment->amount_minor, $payment->currency, $payment->idempotency_key, 'late-refund:'.$refundId);
        abort_unless($reference !== null, 503, __('The sandbox refund could not be confirmed.'));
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
        abort_if((int) $request->requested_by === $approver, 403, __('Someone else must decide this request.'));

        return DB::transaction(function () use ($approver, $request, $approve) {
            $payment = PaymentIntent::query()->where('organization_id', $request->organization_id)->whereKey($request->payment_intent_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::query()->where('organization_id', $payment->organization_id)->whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_if((int) $refund->requested_by === $approver, 403, __('Someone else must decide this request.'));
            $next = $approve ? 'completed' : 'rejected';
            if ($refund->status === $next) {
                return $refund;
            }
            abort_unless($refund->status === 'requested', 409, __('This refund request has already been decided.'));
            if ($approve) {
                abort_unless($refund->currency === $payment->currency, 409, __('The refund no longer matches the payment.'));
                if ($payment->status === 'review_required') {
                    abort_unless($refund->amount_minor === $payment->amount_minor, 409, __('Late payments must be fully compensated.'));
                    $this->compensateLate($payment, (int) $refund->id);
                } else {
                    $this->apply($payment, $refund);
                }
            }
            $refund->update(['status' => $next, 'approved_by' => $approve ? $approver : null, 'decided_at' => now()]);
            $this->audit->record('refund.'.$next, Refund::class, $refund->id, ['status' => 'requested'], ['status' => $next], (int) $refund->organization_id);

            return $refund;
        }, 3);
    }

    private function checkPayment(PaymentIntent $payment): void
    {
        abort_unless($payment->status === 'confirmed' && $payment->provider === 'sandbox', 409, __('Only confirmed sandbox payments can be refunded.'));
        abort_unless($this->gateway->confirmed((string) $payment->provider_reference, $payment->amount_minor, $payment->currency, $payment->idempotency_key), 503, __('Sandbox payments are not available.'));
    }

    /** @return array{Order|null, Contribution|null} */
    private function linked(PaymentIntent $payment): array
    {
        $order = $payment->order_id ? Order::query()->where('organization_id', $payment->organization_id)->lockForUpdate()->find($payment->order_id) : null;
        $contribution = $payment->contribution_id ? Contribution::query()->where('organization_id', $payment->organization_id)->lockForUpdate()->find($payment->contribution_id) : null;
        abort_unless(($order !== null) !== ($contribution !== null), 409, __('Refunds require a single record for this payment.'));

        return [$order, $contribution];
    }

    /** @return Builder<Refund> */
    private function refunds(PaymentIntent $payment): Builder
    {
        return Refund::query()->where('organization_id', $payment->organization_id)->where('payment_intent_id', $payment->id);
    }

    /**
     * Eligible orders have one ticket category and a complete issuance record.
     * Divide the original checkout total cumulatively, including any applied discount.
     *
     * @param  list<string>  $codes
     * @return array{OrderItem, list<int>, int}
     */
    private function selection(PaymentIntent $payment, Order $order, array $codes, int $already): array
    {
        $items = OrderItem::query()->where('order_id', $order->id)->limit(2)->get();
        $item = $items->first();
        $tickets = Ticket::query()->where(['organization_id' => $order->organization_id, 'order_id' => $order->id])
            ->orderBy('id')->lockForUpdate()->get();
        abort_unless($items->count() === 1 && $item && $item->quantity > 1 && $item->quantity <= 50 && $tickets->count() === $item->quantity
            && $tickets->every(fn (Ticket $ticket) => $ticket->user_id === $order->user_id && $ticket->event_id === $order->event_id),
            422, __('This order is not eligible for selected-ticket refunds.'));
        $cancelled = $tickets->where('status', 'cancelled')->count();
        $share = fn (int $count): int => intdiv($payment->amount_minor, $item->quantity) * $count
            + intdiv(($payment->amount_minor % $item->quantity) * $count, $item->quantity);
        abort_unless($already === $share($cancelled),
            409, __('The ticket cancellations must be reconciled before refund.'));
        $selected = $tickets->whereInStrict('public_id', $codes)->where('status', 'valid');
        abort_unless($selected->count() === count($codes), 409, __('Select unused tickets from this order.'));
        $amount = $share($cancelled + count($codes)) - $already;

        return [$item, array_values($selected->map(fn (Ticket $ticket): int => $ticket->id)->all()), $amount];
    }

    private function apply(PaymentIntent $payment, Refund $refund): void
    {
        $this->checkPayment($payment);
        $refundId = (int) $refund->id;
        [$order, $contribution] = $this->linked($payment);
        $already = (int) $this->refunds($payment)->where('status', 'completed')->sum('amount_minor');
        $after = $already + $refund->amount_minor;
        $codes = $refund->ticket_codes ?? [];
        $selection = $order && $codes !== [] ? $this->selection($payment, $order, array_values($codes), $already) : null;
        abort_unless($codes === [] || ($selection !== null && $selection[2] === $refund->amount_minor), 409, __('The selected tickets no longer match this refund.'));
        abort_unless($payment->provider_cost_minor === 0 && $payment->net_minor + $payment->fee_minor === $payment->amount_minor
            && $refund->amount_minor > 0 && $after <= $payment->amount_minor && (! $order || $selection !== null || $already === 0 && $after === $payment->amount_minor),
            409, __('The refund no longer matches the refundable balance.'));
        $providerRefund = $this->gateway->refund((string) $payment->provider_reference, $refund->amount_minor, $payment->currency, $payment->idempotency_key, 'refund:'.$refundId, $payment->amount_minor);
        abort_unless($providerRefund !== null, 503, __('The sandbox refund could not be confirmed.'));
        if ($order && $selection !== null) {
            [$item, $ticketIds] = $selection;
            $count = count($ticketIds);
            $changed = TicketCategory::query()->whereKey($item->ticket_category_id)->where('event_id', $order->event_id)
                ->where('sold', '>=', $count)->decrement('sold', $count);
            abort_unless($changed === 1, 409, __('Ticket inventory must be reconciled before refund.'));
            DB::table('event_seats')->where('event_id', $order->event_id)->whereIn('ticket_id', $ticketIds)->update(['ticket_id' => null, 'status' => 'available', 'updated_at' => now()]);
            Ticket::query()->where('organization_id', $order->organization_id)->where('order_id', $order->id)->whereKey($ticketIds)->update(['status' => 'cancelled']);
            if ($after === $payment->amount_minor) {
                $order->update(['status' => 'refunded']);
            }
        } elseif ($order) {
            $tickets = Ticket::query()->where('organization_id', $payment->organization_id)->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            abort_if($tickets->contains(fn ($ticket) => $ticket->status === 'used'), 409, __('A checked-in ticket cannot be refunded.'));
            foreach (OrderItem::query()->where('order_id', $order->id)->orderBy('ticket_category_id')->get() as $item) {
                $changed = TicketCategory::query()->whereKey($item->ticket_category_id)->where('event_id', $order->event_id)
                    ->where('sold', '>=', $item->quantity)->decrement('sold', $item->quantity);
                abort_unless($changed === 1, 409, __('Ticket inventory must be reconciled before refund.'));
            }
            DB::table('event_seats')->where('event_id', $order->event_id)->whereIn('ticket_id', $tickets->pluck('id'))->update(['ticket_id' => null, 'status' => 'available', 'updated_at' => now()]);
            Ticket::query()->where('organization_id', $payment->organization_id)->where('order_id', $order->id)->where('status', 'valid')->update(['status' => 'cancelled']);
            $order->update(['status' => 'refunded']);
        }
        $fullyRefunded = $after === $payment->amount_minor;
        if ($contribution) {
            $contribution->update([
                'status' => $fullyRefunded ? 'refunded' : 'confirmed',
                'refunded_principal_minor' => RefundProration::portion($contribution->amount_minor, $payment->amount_minor, $after),
            ]);
        }

        $fee = RefundProration::portion($payment->fee_minor, $payment->amount_minor, $after)
            - RefundProration::portion($payment->fee_minor, $payment->amount_minor, $already);
        $net = $refund->amount_minor - $fee;
        $accounts = app(PilotAccounts::class)->forOrganization($payment->organization_id, $payment->currency);
        if ($net > 0) {
            $this->ledger->execute($payment->organization_id, 'Refund '.$refundId, $accounts['ORGANIZER_FUNDS'], $accounts['CASH_CLEARING'], $net, $payment->currency);
        }
        if ($fee > 0) {
            $this->ledger->execute($payment->organization_id, 'Refund fee '.$refundId, $accounts['PLATFORM_REVENUE'], $accounts['CASH_CLEARING'], $fee, $payment->currency);
        }
        $refund->update(['provider_reference' => $providerRefund]);
        if ($fullyRefunded) {
            $payment->update(['status' => 'refunded', 'metadata' => [...($payment->metadata ?? []), 'refund_reference' => $providerRefund]]);
        }
    }
}
