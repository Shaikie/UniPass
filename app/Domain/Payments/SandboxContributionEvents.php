<?php

namespace App\Domain\Payments;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Contributions\ConfirmContribution;
use App\Models\Contribution;
use App\Models\PaymentIntent;
use Illuminate\Support\Facades\DB;

final class SandboxContributionEvents
{
    public function __construct(private PaymentGateway $gateway, private ConfirmContribution $confirm, private AuditRecorder $audit) {}

    public function receive(string $body, string $signature, int $timestamp): string
    {
        $data = $this->gateway->verifyWebhook($body, $signature, $timestamp);
        abort_unless($data !== null, 401, __('Invalid sandbox event signature or payload.'));

        return DB::transaction(function () use ($data) {
            $payment = PaymentIntent::query()->where('provider', 'sandbox')->where('provider_reference', $data['reference'])
                ->whereNotNull('contribution_id')->whereNull('order_id')->lockForUpdate()->firstOrFail();
            abort_unless($payment->amount_minor === $data['amount_minor'] && $payment->currency === $data['currency']
                && $this->gateway->confirmed($data['reference'], $payment->amount_minor, $payment->currency, $payment->idempotency_key), 409, __('The event does not match the payment.'));
            $eventKey = 'sandbox:'.$data['id'];
            $inserted = DB::table('payment_events')->insertOrIgnore([
                'payment_intent_id' => $payment->id, 'event_key' => $eventKey, 'event_type' => $data['type'],
                'payload' => json_encode($data, JSON_THROW_ON_ERROR), 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                $prior = DB::table('payment_events')->where('event_key', $eventKey)->first();
                abort_unless($prior && (int) $prior->payment_intent_id === (int) $payment->id && $prior->event_type === $data['type'], 409, __('This event identifier already represents a different payment event.'));

                return 'duplicate';
            }
            if (in_array($payment->status, ['confirmed', 'refunded', 'review_required', 'compensated'], true)) {
                return 'recorded_without_change';
            }
            if ($data['type'] === 'payment.failed') {
                if ($payment->status === 'pending') {
                    $this->mark($payment, 'failed');
                }

                return 'failed';
            }
            if ($payment->status !== 'pending' || ! $payment->expires_at || ! $payment->expires_at->isFuture()) {
                $this->mark($payment, 'review_required');

                return 'review_required';
            }
            $this->confirm->apply($payment);

            return 'confirmed';
        }, 3);
    }

    public function expire(): int
    {
        $ids = PaymentIntent::query()->where('provider', 'sandbox')->where('status', 'pending')
            ->whereNotNull('contribution_id')->where('expires_at', '<=', now())->orderBy('id')->limit(200)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += (int) DB::transaction(function () use ($id) {
                $payment = PaymentIntent::query()->where('provider', 'sandbox')->where('status', 'pending')
                    ->where('expires_at', '<=', now())->whereKey($id)->lockForUpdate()->first();
                if (! $payment) {
                    return false;
                }
                $this->mark($payment, 'expired');

                return true;
            }, 3);
        }

        return $count;
    }

    private function mark(PaymentIntent $payment, string $status): void
    {
        $before = $payment->status;
        $payment->update(['status' => $status]);
        Contribution::query()->where('organization_id', $payment->organization_id)->where('id', $payment->contribution_id)
            ->whereIn('status', ['pending', 'failed', 'expired'])->update(['status' => $status]);
        $this->audit->record('sandbox.payment.'.$status, PaymentIntent::class, $payment->id, ['status' => $before], ['status' => $status], (int) $payment->organization_id);
    }
}
