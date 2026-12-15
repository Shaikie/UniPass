<?php

namespace App\Domain\Payments;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Ticketing\CompleteTicketPayment;
use App\Models\Event;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;

final class SandboxTicketEvents
{
    public function __construct(private PaymentGateway $gateway, private CompleteTicketPayment $complete, private AuditRecorder $audit) {}

    public function receive(string $body, string $signature, int $timestamp): string
    {
        $data = $this->gateway->verifyWebhook($body, $signature, $timestamp);
        abort_unless($data !== null, 401, 'Invalid sandbox event signature or payload.');
        $id = PaymentIntent::query()->where('provider', 'sandbox')->where('provider_reference', $data['reference'])
            ->whereNotNull('order_id')->whereNull('contribution_id')->whereNotNull('expires_at')->firstOrFail()->id;

        return DB::transaction(function () use ($id, $data) {
            $seed = PaymentIntent::query()->findOrFail($id);
            $item = DB::table('order_items')->where('order_id', $seed->order_id)->sole();
            $category = TicketCategory::query()->whereKey($item->ticket_category_id)->lockForUpdate()->firstOrFail();
            $payment = PaymentIntent::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $order = Order::query()->where('organization_id', $payment->organization_id)->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $order->event_id === (int) $category->event_id && $order->total_minor === $data['amount_minor']
                && $order->currency === $data['currency'] && $payment->amount_minor === $order->total_minor
                && $payment->currency === $order->currency && $payment->fee_minor === $order->fee_minor
                && $payment->net_minor + $payment->fee_minor === $payment->amount_minor
                && $this->gateway->confirmed($data['reference'], $payment->amount_minor, $payment->currency, $payment->idempotency_key), 409, 'The event does not match the payment.');
            $eventKey = 'sandbox:'.$data['id'];
            $added = DB::table('payment_events')->insertOrIgnore([
                'payment_intent_id' => $payment->id, 'event_key' => $eventKey, 'event_type' => $data['type'],
                'payload' => json_encode($data, JSON_THROW_ON_ERROR), 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $added) {
                // A concurrent delivery may have committed after our first read.
                $prior = DB::table('payment_events')->where('event_key', $eventKey)->lockForUpdate()->first();
                abort_unless($prior && (int) $prior->payment_intent_id === (int) $payment->id && $prior->event_type === $data['type'], 409, 'This event ID is already in use.');

                return 'duplicate';
            }
            if (in_array($payment->status, ['confirmed', 'refunded', 'review_required', 'compensated'], true)) {
                return 'recorded_without_change';
            }
            if ($data['type'] === 'payment.failed') {
                if ($payment->status === 'pending') {
                    $this->release($order, $payment, 'failed');
                }

                return 'failed';
            }

            $allocation = DB::table('reservations')->where([
                'id' => $payment->metadata['allocation_id'] ?? null, 'organization_id' => $order->organization_id,
                'ticket_category_id' => $category->id, 'event_id' => $order->event_id, 'user_id' => $order->user_id, 'quantity' => $item->quantity,
                'status' => 'payment_held',
            ])->where('expires_at', '>', now())->lockForUpdate()->first();
            $seatId = $payment->metadata['seat_hold_id'] ?? null;
            $seat = $seatHold = null;
            if ($seatId !== null) {
                $seatHold = DB::table('seat_holds')->where(['id' => $seatId, 'event_id' => $order->event_id, 'user_id' => $order->user_id])
                    ->where('status', 'held')->where('expires_at', '>', now())->first();
                if ($seatHold) {
                    $seat = DB::table('event_seats')->where(['id' => $seatHold->event_seat_id, 'event_id' => $order->event_id, 'status' => 'available'])->lockForUpdate()->first();
                    $seatHold = DB::table('seat_holds')->where('id', $seatId)->where('status', 'held')
                        ->where('expires_at', '>', now())->lockForUpdate()->first();
                }
            }
            $event = Event::query()->where('organization_id', $order->organization_id)->find($order->event_id);
            $canIssue = $event && $event->ends_at->isFuture() && in_array($event->status, ['published', 'registration_open', 'ongoing', 'closed'], true)
                && $payment->status === 'pending' && $order->status === 'pending'
                && $payment->expires_at?->isFuture() && $order->expires_at?->isFuture()
                && $allocation && $category->sold + (int) $item->quantity <= $category->inventory
                && ($seatId === null || ($seat && $seatHold));
            if (! $canIssue) {
                $this->release($order, $payment, 'review_required');

                return 'review_required';
            }

            $this->complete->execute($order, $payment, $category, (int) $item->quantity, $allocation, $seat, $seatHold);
            $this->audit->record('sandbox.ticket.confirmed', PaymentIntent::class, $payment->id, ['status' => 'pending'], ['status' => 'confirmed'], (int) $payment->organization_id);

            return 'confirmed';
        }, 3);
    }

    public function expire(): int
    {
        $ids = PaymentIntent::query()->where('provider', 'sandbox')->where('status', 'pending')
            ->whereNotNull('order_id')->where('expires_at', '<=', now())->orderBy('id')->limit(200)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += (int) DB::transaction(function () use ($id) {
                $payment = PaymentIntent::query()->whereKey($id)->where('status', 'pending')->where('expires_at', '<=', now())->lockForUpdate()->first();
                if (! $payment) {
                    return false;
                }
                $order = Order::query()->where('organization_id', $payment->organization_id)->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
                $this->release($order, $payment, 'expired');

                return true;
            }, 3);
        }

        return $count;
    }

    private function release(Order $order, PaymentIntent $payment, string $status): void
    {
        $before = $payment->status;
        DB::table('reservations')->where(['id' => $payment->metadata['allocation_id'] ?? null, 'organization_id' => $order->organization_id,
            'event_id' => $order->event_id, 'user_id' => $order->user_id, 'status' => 'payment_held'])
            ->update(['status' => 'expired', 'updated_at' => now()]);
        DB::table('seat_holds')->where(['id' => $payment->metadata['seat_hold_id'] ?? null, 'event_id' => $order->event_id,
            'user_id' => $order->user_id, 'status' => 'held'])->update(['status' => 'expired', 'updated_at' => now()]);
        $payment->update(['status' => $status]);
        $order->update(['status' => $status]);
        $this->audit->record('sandbox.ticket.'.$status, PaymentIntent::class, $payment->id, ['status' => $before], ['status' => $status], (int) $payment->organization_id);
    }
}
