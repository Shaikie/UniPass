<?php

namespace App\Domain\Contributions;

use App\Domain\Fees\CheckoutFees;
use App\Domain\Payments\PaymentGateway;
use App\Models\Campaign;
use App\Models\Contribution;
use App\Models\PaymentIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MakeContribution
{
    public function __construct(private CheckoutFees $fees, private PaymentGateway $gateway, private ConfirmContribution $confirm) {}

    public function execute(Campaign $campaign, ?int $userId, int $amountMinor, bool $anonymous, string $idempotencyKey, ?int $quotedTotal = null, ?int $maximumTotal = null): Contribution
    {
        if ($amountMinor < 1) {
            throw new \InvalidArgumentException('Contribution must be positive.');
        }

        return DB::transaction(function () use ($campaign, $userId, $amountMinor, $anonymous, $idempotencyKey, $quotedTotal, $maximumTotal) {
            $campaign = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $idempotencyKey = hash('sha256', "contribution:$userId:$idempotencyKey");
            $existing = PaymentIntent::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing?->contribution_id) {
                $contribution = Contribution::findOrFail($existing->contribution_id);
                abort_unless((int) $contribution->campaign_id === (int) $campaign->id && $contribution->amount_minor === $amountMinor && (bool) $contribution->anonymous === $anonymous && ($quotedTotal === null || $existing->amount_minor === $quotedTotal), 409, __('This checkout has already been used for a different contribution.'));

                abort_if($maximumTotal !== null && $existing->amount_minor > $maximumTotal, 409, __('The contribution exceeds the approved sandbox limit.'));

                return $contribution;
            }
            abort_if($anonymous && ! $campaign->allow_anonymous, 422, __('This campaign does not accept anonymous contributions.'));
            if ($campaign->status !== 'published' || ($campaign->deadline && now()->gte($campaign->deadline))) {
                abort(409, __('This campaign is not accepting contributions.'));
            }
            if ($campaign->fixed_amount_minor !== null && $campaign->fixed_amount_minor !== $amountMinor) {
                abort(422, __('This campaign requires a fixed contribution amount.'));
            }
            $quote = $this->fees->quote($amountMinor, $this->fees->settings((int) $campaign->organization_id, 'contribution', $campaign->fee_type));
            abort_unless($quotedTotal === null || $quotedTotal === $quote['total_minor'], 409, __('The contribution total changed. Refresh and review the new total.'));
            abort_if($maximumTotal !== null && $quote['total_minor'] > $maximumTotal, 409, __('The contribution exceeds the approved sandbox limit.'));
            $contribution = Contribution::create(['organization_id' => $campaign->organization_id, 'campaign_id' => $campaign->id, 'user_id' => $userId, 'amount_minor' => $amountMinor, 'currency' => $campaign->currency, 'status' => 'pending', 'anonymous' => $anonymous, 'public_id' => (string) Str::ulid()]);
            $async = (bool) config('unipass.sandbox_async_contributions');
            $payment = PaymentIntent::create([
                'organization_id' => $campaign->organization_id, 'contribution_id' => $contribution->id, 'idempotency_key' => $idempotencyKey,
                'provider' => 'sandbox', 'status' => 'pending', 'amount_minor' => $quote['total_minor'], 'fee_minor' => $quote['fee_minor'],
                'net_minor' => $quote['net_minor'], 'metadata' => ['checkout_quote' => $quote], 'currency' => $campaign->currency, 'expires_at' => $async ? now()->addMinutes(10) : null,
            ]);
            $result = $this->gateway->initiate($payment->amount_minor, $payment->currency, $idempotencyKey);
            abort_unless($this->gateway->confirmed($result['reference'], $payment->amount_minor, $payment->currency, $payment->idempotency_key), 503, __('Sandbox payment could not be verified.'));
            $payment->update(['provider_reference' => $result['reference']]);
            if (! $async) {
                $this->confirm->apply($payment);
            }

            return $contribution->refresh();
        });
    }
}
