<?php
namespace App\Domain\Contributions;

use App\Domain\Fees\FeeEngine;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Payments\SandboxGateway;
use App\Models\Campaign;
use App\Models\Contribution;
use App\Models\PaymentIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MakeContribution
{
    public function __construct(private FeeEngine $fees, private SandboxGateway $gateway, private PostLedgerTransaction $ledger) {}
    public function execute(Campaign $campaign, ?int $userId, int $amountMinor, bool $anonymous, string $idempotencyKey): Contribution
    {
        if ($amountMinor < 1) throw new \InvalidArgumentException('Contribution must be positive.');
        return DB::transaction(function () use ($campaign, $userId, $amountMinor, $anonymous, $idempotencyKey) {
            $campaign->refresh();
            if ($campaign->status !== 'published' || ($campaign->deadline && now()->isAfter($campaign->deadline))) throw new \RuntimeException('This campaign is not accepting contributions.');
            if ($campaign->fixed_amount_minor !== null && $campaign->fixed_amount_minor !== $amountMinor) throw new \InvalidArgumentException('This campaign requires a fixed contribution amount.');
            $existing = PaymentIntent::query()->where('idempotency_key',$idempotencyKey)->first();
            if ($existing?->contribution_id) return Contribution::findOrFail($existing->contribution_id);
            $fee = $this->fees->commission($amountMinor, 0);
            $contribution = Contribution::create(['organization_id'=>$campaign->organization_id,'campaign_id'=>$campaign->id,'user_id'=>$anonymous ? null : $userId,'amount_minor'=>$amountMinor,'currency'=>$campaign->currency,'status'=>'pending','anonymous'=>$anonymous,'public_id'=>(string) Str::ulid()]);
            $payment = PaymentIntent::create(['organization_id'=>$campaign->organization_id,'contribution_id'=>$contribution->id,'idempotency_key'=>$idempotencyKey,'provider'=>'sandbox','status'=>'pending','amount_minor'=>$amountMinor+$fee,'fee_minor'=>$fee,'net_minor'=>$amountMinor,'currency'=>$campaign->currency]);
            $result = $this->gateway->initiate($payment->amount_minor,$payment->currency,$idempotencyKey);
            if (!$this->gateway->verify($result['reference'],$payment->amount_minor,$payment->currency)) throw new \RuntimeException('Payment verification failed.');
            $payment->update(['provider_reference'=>$result['reference'],'status'=>'confirmed']);
            $contribution->update(['status'=>'confirmed']);
            $cash = (int) DB::table('ledger_accounts')->where(['organization_id'=>$campaign->organization_id,'code'=>'CASH_CLEARING'])->value('id');
            $organizer = (int) DB::table('ledger_accounts')->where(['organization_id'=>$campaign->organization_id,'code'=>'ORGANIZER_FUNDS'])->value('id');
            if ($cash && $organizer) $this->ledger->execute($campaign->organization_id, 'Contribution '.$contribution->public_id, $cash, $organizer, $amountMinor, $campaign->currency);
            return $contribution->fresh();
        });
    }
}
