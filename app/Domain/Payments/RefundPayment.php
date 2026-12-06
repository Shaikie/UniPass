<?php
namespace App\Domain\Payments;

use App\Domain\Ledger\PostLedgerTransaction;
use App\Models\PaymentIntent;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RefundPayment
{
    public function __construct(private PostLedgerTransaction $ledger, private SandboxGateway $gateway) {}

    public function execute(int $userId, PaymentIntent $payment, int $amountMinor): Refund
    {
        return DB::transaction(function () use ($userId, $payment, $amountMinor) {
            $payment = PaymentIntent::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== 'confirmed') throw new \RuntimeException('Only confirmed payments can be refunded.');
            $alreadyRefunded = (int) Refund::query()->where('payment_intent_id',$payment->id)->whereIn('status',['approved','processing','completed'])->sum('amount_minor');
            if ($amountMinor < 1 || $alreadyRefunded + $amountMinor > $payment->amount_minor) throw new \InvalidArgumentException('Refund exceeds the refundable payment balance.');
            if (!$this->gateway->verify((string) $payment->provider_reference, $payment->amount_minor, $payment->currency)) throw new \RuntimeException('Payment provider verification failed.');
            $refund = Refund::create(['organization_id'=>$payment->organization_id,'payment_intent_id'=>$payment->id,'amount_minor'=>$amountMinor,'currency'=>$payment->currency,'status'=>'completed','requested_by'=>$userId]);
            $cash = (int) DB::table('ledger_accounts')->where(['organization_id'=>$payment->organization_id,'code'=>'CASH_CLEARING'])->value('id');
            $organizer = (int) DB::table('ledger_accounts')->where(['organization_id'=>$payment->organization_id,'code'=>'ORGANIZER_FUNDS'])->value('id');
            if ($cash && $organizer) $this->ledger->execute($payment->organization_id, 'Refund '.Str::ulid(), $organizer, $cash, $amountMinor, $payment->currency);
            if ($alreadyRefunded + $amountMinor === $payment->amount_minor) $payment->update(['status'=>'refunded']);
            return $refund->fresh();
        });
    }
}
