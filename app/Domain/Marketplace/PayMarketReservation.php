<?php

namespace App\Domain\Marketplace;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Payments\PaymentGateway;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class PayMarketReservation
{
    public function __construct(private MarketAccess $access, private PaymentGateway $gateway, private PilotAccounts $accounts, private PostLedgerTransaction $ledger, private AuditRecorder $audit) {}

    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox'
            && (bool) config('unipass.market_sandbox_checkout');
    }

    /** @return array{code: string, status: string, amount_minor: int, currency: string} */
    public function execute(Organization $org, User $user, string $code, int $quoted, string $requestKey): array
    {
        abort_unless(self::enabled(), 404);
        abort_unless($this->access->canBrowse($org, $user), 403);

        $scope = DB::table('market_reservations')->where(['organization_id' => $org->id, 'public_code' => $code, 'user_id' => $user->id]);
        $offerId = (clone $scope)->value('offer_id');
        abort_unless($offerId, 404);

        return DB::transaction(function () use ($org, $user, $quoted, $requestKey, $offerId, $scope) {
            $membership = DB::table('memberships')->where(['organization_id' => $org->id, 'user_id' => $user->id])->lockForUpdate()->first(['status']);
            abort_unless($membership?->status === 'active', 403);
            // Keep the offer/reservation lock order shared with reservation management.
            $offer = DB::table('market_offers as p')->join('market_vendors as v', fn ($join) => $join->on('v.id', '=', 'p.vendor_id')->on('v.organization_id', '=', 'p.organization_id'))
                ->where(['p.organization_id' => $org->id, 'p.id' => $offerId])->select('p.*', 'v.user_id as vendor_user', 'v.status as vendor_status')->lockForUpdate()->first();
            $hold = (clone $scope)->lockForUpdate()->first();
            abort_unless($offer && $hold && (int) $offer->vendor_user !== (int) $user->id && (int) $hold->offer_id === (int) $offerId, 404);
            $total = (int) $hold->quoted_unit_price * (int) $hold->quantity;
            abort_unless($total > 0 && $total === $quoted && $hold->currency === $offer->currency, 409, __('The reservation amount is unavailable or changed.'));
            $key = hash('sha256', 'market:'.$org->id.':'.$user->id.':'.$hold->id.':'.$requestKey);
            $prior = DB::table('market_payments')->where(['organization_id' => $org->id, 'reservation_id' => $hold->id])->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->idempotency_key, $key), 409, __('This reservation was already paid.'));

                return ['code' => $hold->public_code, 'status' => $hold->status, 'amount_minor' => (int) $prior->amount_minor, 'currency' => $prior->currency];
            }
            abort_unless($hold->sandbox_checkout_required && $hold->status === 'held' && now()->lt($hold->expires_at) && $offer->status === 'approved'
                && $offer->vendor_status === 'approved', 409, __('The listing or reservation is no longer available.'));
            if ($offer->event_id !== null) {
                abort_unless(DB::table('events')->where(['id' => $offer->event_id, 'organization_id' => $org->id])
                    ->whereIn('visibility', ['public', 'restricted'])->whereIn('status', ['published', 'registration_open', 'ongoing'])
                    ->where('ends_at', '>', now())->lockForUpdate()->first(['id']) !== null, 409, __('This event is not accepting marketplace checkout.'));
            }
            $details = $this->gateway->initiate($total, $hold->currency, $key);
            abort_unless($details['provider'] === 'sandbox'
                && $this->gateway->confirmed($details['reference'], $total, $hold->currency, $key), 503, __('Sandbox payment was not confirmed; try again before the hold expires.'));
            abort_unless(now()->lt($hold->expires_at), 409, __('The reservation expired during checkout.'));
            $accounts = $this->accounts->forOrganization((int) $org->id, $hold->currency);
            $vendorCode = 'MARKET_VENDOR_'.$offer->vendor_id;
            DB::table('ledger_accounts')->insertOrIgnore([
                'organization_id' => $org->id, 'code' => $vendorCode, 'name' => 'Marketplace vendor #'.$offer->vendor_id.' funds',
                'type' => 'liability', 'currency' => $hold->currency, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $vendorAccount = DB::table('ledger_accounts')->where(['organization_id' => $org->id, 'code' => $vendorCode, 'currency' => $hold->currency, 'type' => 'liability'])->value('id');
            abort_unless($vendorAccount, 409, __('The vendor account is unavailable.'));
            $transaction = $this->ledger->execute((int) $org->id, 'Marketplace payment '.$hold->public_code, $accounts['CASH_CLEARING'], (int) $vendorAccount, $total, $hold->currency);
            DB::table('market_payments')->insert([
                'organization_id' => $org->id, 'reservation_id' => $hold->id, 'ledger_transaction_id' => $transaction,
                'idempotency_key' => $key, 'provider_reference' => $details['reference'], 'provider' => 'sandbox',
                'amount_minor' => $total, 'currency' => $hold->currency, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $scope->update(['status' => 'paid', 'updated_at' => now()]);
            $this->audit->record('market.reservation.paid', 'market_reservation', $hold->id, ['status' => 'held'], ['status' => 'paid', 'amount_minor' => $total, 'currency' => $hold->currency], (int) $org->id);

            return ['code' => $hold->public_code, 'status' => 'paid', 'amount_minor' => $total, 'currency' => $hold->currency];
        }, 3);
    }
}
