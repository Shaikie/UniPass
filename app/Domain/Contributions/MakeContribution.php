<?php

namespace App\Domain\Contributions;

use App\Domain\Fees\FeeEngine;
use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Payments\PaymentGateway;
use App\Models\Campaign;
use App\Models\Contribution;
use App\Models\PaymentIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MakeContribution
{
    public function __construct(private FeeEngine $fees, private PaymentGateway $gateway, private PostLedgerTransaction $ledger) {}

    public function execute(Campaign $campaign, ?int $userId, int $amountMinor, bool $anonymous, string $idempotencyKey): Contribution
    {
        if ($amountMinor < 1) {
            throw new \InvalidArgumentException('Contribution must be positive.');
        }

        return DB::transaction(function () use ($campaign, $userId, $amountMinor, $anonymous, $idempotencyKey) {
            $campaign = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $idempotencyKey = hash('sha256', "contribution:$userId:$idempotencyKey");
            $existing = PaymentIntent::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing?->contribution_id) {
                $contribution = Contribution::findOrFail($existing->contribution_id);
                abort_unless((int) $contribution->campaign_id === (int) $campaign->id && $contribution->amount_minor === $amountMinor && (bool) $contribution->anonymous === $anonymous, 409, 'This checkout has already been used for a different contribution.');

                return $contribution;
            }
            abort_if($anonymous && ! $campaign->allow_anonymous, 422, 'This campaign does not accept anonymous contributions.');
            if ($campaign->status !== 'published' || ($campaign->deadline && now()->isAfter($campaign->deadline))) {
                abort(409, 'This campaign is not accepting contributions.');
            }
            if ($campaign->fixed_amount_minor !== null && $campaign->fixed_amount_minor !== $amountMinor) {
                abort(422, 'This campaign requires a fixed contribution amount.');
            }
            $fee = $this->fees->commission($amountMinor, 0);
            $contribution = Contribution::create(['organization_id' => $campaign->organization_id, 'campaign_id' => $campaign->id, 'user_id' => $userId, 'amount_minor' => $amountMinor, 'currency' => $campaign->currency, 'status' => 'pending', 'anonymous' => $anonymous, 'public_id' => (string) Str::ulid()]);
            $payment = PaymentIntent::create(['organization_id' => $campaign->organization_id, 'contribution_id' => $contribution->id, 'idempotency_key' => $idempotencyKey, 'provider' => 'sandbox', 'status' => 'pending', 'amount_minor' => $amountMinor + $fee, 'fee_minor' => $fee, 'net_minor' => $amountMinor, 'currency' => $campaign->currency]);
            $result = $this->gateway->initiate($payment->amount_minor, $payment->currency, $idempotencyKey);
            if (! $this->gateway->confirmed($result['reference'], $payment->amount_minor, $payment->currency, $payment->idempotency_key)) {
                throw new \RuntimeException('Payment verification failed.');
            }
            $payment->update(['provider_reference' => $result['reference'], 'status' => 'confirmed']);
            $contribution->update(['status' => 'confirmed']);
            $accounts = app(PilotAccounts::class)->forOrganization($campaign->organization_id, $campaign->currency);
            $this->ledger->execute($campaign->organization_id, 'Contribution '.$contribution->public_id, $accounts['CASH_CLEARING'], $accounts['ORGANIZER_FUNDS'], $amountMinor, $campaign->currency);

            return $contribution->fresh();
        });
    }
}
