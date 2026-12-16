<?php

namespace App\Domain\Payments;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Seating\SeatAllocation;
use App\Domain\Ticketing\CompleteTicketPayment;
use App\Models\Event;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;

final class SandboxTicketEvents
{
    public function __construct(private PaymentGateway $gateway, private CompleteTicketPayment $complete, private AuditRecorder $audit, private SeatAllocation $seating) {}

    public function receive(string $body, string $signature, int $timestamp): string
    {
        $data = $this->gateway->verifyWebhook($body, $signature, $timestamp);
        abort_unless($data !== null, 401, __('Invalid sandbox event signature or payload.'));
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
                && $this->gateway->confirmed($data['reference'], $payment->amount_minor, $payment->currency, $payment->idempotency_key), 409, __('The event does not match the payment.'));
            $eventKey = 'sandbox:'.$data['id'];
            $added = DB::table('payment_events')->insertOrIgnore([
                'payment_intent_id' => $payment->id, 'event_key' => $eventKey, 'event_type' => $data['type'],
                'payload' => json_encode($data, JSON_THROW_ON_ERROR), 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $added) {
                // A concurrent delivery may have committed after our first read.
                $prior = DB::table('payment_events')->where('event_key', $eventKey)->lockForUpdate()->first();
                abort_unless($prior && (int) $prior->payment_intent_id === (int) $payment->id && $prior->event_type === $data['type'], 409, __('This event ID is already in use.'));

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
            $holdIds = $this->holdIds($payment);
            $seats = $order->user_id === null ? [] : $this->seating->lock($order->event_id, $order->user_id, $holdIds,
                isset($payment->metadata['seat_hold_ids'], $allocation->id) ? (int) $allocation->id : null);
            $event = Event::query()->where('organization_id', $order->organization_id)->find($order->event_id);
            $canIssue = $event && $event->ends_at->isFuture() && in_array($event->status, ['published', 'registration_open', 'ongoing', 'closed'], true)
                && $payment->status === 'pending' && $order->status === 'pending'
                && $payment->expires_at?->isFuture() && $order->expires_at?->isFuture()
                && $allocation && $category->sold + (int) $item->quantity <= $category->inventory
                && ($event->eventSeats()->exists() ? count($seats) === (int) $item->quantity : $holdIds === []);
            if (! $canIssue) {
                $this->release($order, $payment, 'review_required');

                return 'review_required';
            }

            $this->complete->execute($order, $payment, $category, (int) $item->quantity, $allocation, $seats);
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
        $holds = DB::table('seat_holds')->whereIn('id', $this->holdIds($payment))
            ->where(['event_id' => $order->event_id, 'user_id' => $order->user_id, 'status' => 'held']);
        if (isset($payment->metadata['seat_hold_ids'])) {
            $holds->where('reservation_id', $payment->metadata['allocation_id'] ?? null);
        }
        $holds->update(['status' => 'expired', 'updated_at' => now()]);
        $payment->update(['status' => $status]);
        $order->update(['status' => $status]);
        $this->audit->record('sandbox.ticket.'.$status, PaymentIntent::class, $payment->id, ['status' => $before], ['status' => $status], (int) $payment->organization_id);
    }

    /** @return list<int> */
    private function holdIds(PaymentIntent $payment): array
    {
        $meta = $payment->metadata ?? [];
        if (! array_key_exists('seat_hold_ids', $meta)) {
            return is_int($meta['seat_hold_id'] ?? null) ? [$meta['seat_hold_id']] : [];
        }
        $ids = $meta['seat_hold_ids'];
        if (! is_array($ids) || ! array_is_list($ids)) {
            return [];
        }

        return array_values(array_filter($ids, fn ($id) => is_int($id) && $id > 0));
    }
}
