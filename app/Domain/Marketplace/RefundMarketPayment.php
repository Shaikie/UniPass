<?php

namespace App\Domain\Marketplace;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Payments\PaymentGateway;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class RefundMarketPayment
{
    public function __construct(private OrganizationAuthorization $roles, private PaymentGateway $gateway, private PostLedgerTransaction $ledger, private AuditRecorder $audit) {}

    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox';
    }

    /** @return array{id: int, status: string} */
    public function request(Organization $org, User $user, string $code): array
    {
        abort_unless(self::enabled(), 404);
        $seed = DB::table('market_reservations')->where(['organization_id' => $org->id, 'public_code' => $code, 'user_id' => $user->id])->first();
        abort_unless($seed !== null, 404);

        return DB::transaction(function () use ($org, $user, $seed) {
            [$hold, $payment] = $this->locked($org, $seed);
            abort_unless((int) $hold->user_id === (int) $user->id, 404);
            $prior = $this->refundQuery($org, $payment->id)->lockForUpdate()->first();
            if ($prior) {
                return ['id' => $prior->id, 'status' => $prior->status];
            }
            abort_unless($hold->status === 'paid', 409, __('Only an unused paid pickup can be refunded.'));
            $id = DB::table('market_refunds')->insertGetId([
                'organization_id' => $org->id, 'payment_id' => $payment->id, 'requested_by' => $user->id,
                'status' => 'requested', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('market.refund.requested', 'market_refund', $id, null, ['payment_id' => $payment->id], (int) $org->id);

            return ['id' => $id, 'status' => 'requested'];
        }, 3);
    }

    /** @return array{id: int, status: string} */
    public function decide(Organization $org, User $user, int $refundId, bool $approve): array
    {
        abort_unless(self::enabled(), 404);
        abort_unless($this->roles->forOrganization((int) $org->id, (int) $user->id, 'refunds.decide'), 403);
        $seed = DB::table('market_refunds as r')->join('market_payments as p', fn ($join) => $join->on('p.id', '=', 'r.payment_id')->on('p.organization_id', '=', 'r.organization_id'))
            ->join('market_reservations as h', fn ($join) => $join->on('h.id', '=', 'p.reservation_id')->on('h.organization_id', '=', 'p.organization_id'))
            ->where(['r.organization_id' => $org->id, 'r.id' => $refundId])->first(['h.id', 'h.offer_id']);
        abort_unless($seed !== null, 404);

        return DB::transaction(function () use ($org, $user, $refundId, $approve, $seed) {
            [$hold, $payment, $offer] = $this->locked($org, $seed);
            $refund = $this->refundQuery($org, $payment->id)->where('id', $refundId)->lockForUpdate()->first();
            abort_unless($refund !== null, 404);
            abort_if((int) $refund->requested_by === (int) $user->id || (int) $offer->vendor_user === (int) $user->id, 403, __('An independent finance approver must decide this refund.'));
            $next = $approve ? 'completed' : 'rejected';
            if ($refund->status === $next) {
                return ['id' => $refundId, 'status' => $next];
            }
            abort_unless($refund->status === 'requested' && $hold->status === 'paid', 409, __('This refund or reservation is already closed.'));
            $data = ['status' => $next, 'decided_by' => $user->id, 'updated_at' => now()];
            if ($approve) {
                $amount = (int) $payment->amount_minor;
                $balances = DB::table('ledger_transactions as t')->join('ledger_entries as e', 'e.ledger_transaction_id', '=', 't.id')
                    ->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
                    ->where(['t.id' => $payment->ledger_transaction_id, 't.organization_id' => $org->id, 'a.organization_id' => $org->id])
                    ->where(['e.currency' => $payment->currency, 'a.currency' => $payment->currency, 'e.amount_minor' => $amount])
                    ->get(['e.direction', 'a.id', 'a.code']);
                $debit = $balances->firstWhere('direction', 'debit');
                $credit = $balances->firstWhere('direction', 'credit');
                abort_unless($amount > 0 && $balances->count() === 2 && $debit?->code === 'CASH_CLEARING'
                    && $credit?->code === 'MARKET_VENDOR_'.$offer->vendor_id, 409, __('The original ledger allocation needs review.'));
                $provider = $this->gateway->refund($payment->provider_reference, $amount, $payment->currency, $payment->idempotency_key, 'market-refund:'.$refundId);
                abort_unless($provider !== null, 503, __('Sandbox refund was not confirmed.'));
                $data['provider_reference'] = $provider;
                $data['ledger_transaction_id'] = $this->ledger->execute((int) $org->id, 'Marketplace refund '.$hold->public_code,
                    (int) $credit->id, (int) $debit->id, $amount, $payment->currency);
                DB::table('market_reservations')->where(['organization_id' => $org->id, 'id' => $hold->id])
                    ->update(['status' => 'refunded', 'updated_at' => now()]);
            }
            $this->refundQuery($org, $payment->id)->where('id', $refundId)->update($data);
            $this->audit->record('market.refund.'.$next, 'market_refund', $refundId, ['status' => 'requested'], ['status' => $next], (int) $org->id);

            return ['id' => $refundId, 'status' => $next];
        }, 3);
    }

    private function refundQuery(Organization $org, int $paymentId): Builder
    {
        return DB::table('market_refunds')->where(['organization_id' => $org->id, 'payment_id' => $paymentId]);
    }

    /** @return array{\stdClass, \stdClass, \stdClass} */
    private function locked(Organization $org, \stdClass $seed): array
    {
        // Same order as checkout/pickup; the offer lock serializes stock release.
        $offer = DB::table('market_offers as p')->join('market_vendors as v', fn ($join) => $join->on('v.id', '=', 'p.vendor_id')->on('v.organization_id', '=', 'p.organization_id'))
            ->where(['p.organization_id' => $org->id, 'p.id' => $seed->offer_id])->select('p.vendor_id', 'v.user_id as vendor_user')->lockForUpdate()->first();
        $hold = DB::table('market_reservations')->where(['organization_id' => $org->id, 'offer_id' => $seed->offer_id, 'id' => $seed->id])->lockForUpdate()->first();
        $payment = DB::table('market_payments')->where(['organization_id' => $org->id, 'reservation_id' => $seed->id, 'provider' => 'sandbox'])->lockForUpdate()->first();
        abort_unless($offer && $hold && $payment, 404);

        return [$hold, $payment, $offer];
    }
}
