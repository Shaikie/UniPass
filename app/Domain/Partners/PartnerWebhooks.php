<?php

namespace App\Domain\Partners;

use App\Domain\Audit\AuditRecorder;
use App\Models\Event;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class PartnerWebhooks
{
    public function __construct(private PartnerWebhookDestination $destinations, private AuditRecorder $audit) {}

    public function change(Organization $organization, string $alias, bool $enable): void
    {
        abort_unless(preg_match('/^[a-z0-9_-]{1,64}$/D', $alias) && (! $enable || $this->destinations->settings($alias, $organization->slug)), 422, __('Unknown or invalid approved destination alias.'));
        DB::transaction(function () use ($organization, $alias, $enable) {
            Organization::query()->whereKey($organization->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $match = ['organization_id' => $organization->id, 'destination' => $alias];
            if ($enable) {
                $existing = DB::table('partner_webhook_subscriptions')->where($match)->first();
                if ($existing) {
                    DB::table('partner_webhook_subscriptions')->where($match)->update(['revoked_at' => null, 'updated_at' => now()]);
                } else {
                    DB::table('partner_webhook_subscriptions')->insert([...$match, 'created_at' => now(), 'updated_at' => now()]);
                }
            } else {
                $id = DB::table('partner_webhook_subscriptions')->where($match)->value('id');
                DB::table('partner_webhook_subscriptions')->where($match)->update(['revoked_at' => now(), 'updated_at' => now()]);
                DB::table('partner_webhook_deliveries')->where('organization_id', $organization->id)->where('subscription_id', $id)
                    ->whereIn('status', ['queued', 'sending'])->update(['status' => 'cancelled', 'lease' => null, 'updated_at' => now()]);
            }
            $this->audit->record($enable ? 'partner.webhook.enabled' : 'partner.webhook.disabled',
                'partner_webhook_subscription', $alias, null, null, (int) $organization->id);
        }, 3);
    }

    public function queue(Event $event): void
    {
        if (! $this->publicEvent($event)) {
            return;
        }
        foreach (DB::table('partner_webhook_subscriptions')->where('organization_id', $event->organization_id)->whereNull('revoked_at')->pluck('id') as $id) {
            DB::table('partner_webhook_deliveries')->insertOrIgnore([
                'organization_id' => $event->organization_id, 'event_id' => $event->id, 'subscription_id' => $id,
                'event_snapshot' => json_encode([
                    'id' => $event->id, 'slug' => $event->slug, 'title' => $event->title, 'venue' => $event->venue,
                    'starts_at' => $event->starts_at->toIso8601String(), 'ends_at' => $event->ends_at->toIso8601String(),
                ], JSON_THROW_ON_ERROR),
                'public_id' => (string) Str::ulid(), 'status' => 'queued', 'due_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function deliverDue(): int
    {
        if (! config('partner_webhooks.enabled')) {
            return 0;
        }
        $ids = DB::table('partner_webhook_deliveries')->whereIn('status', ['queued', 'sending'])
            ->where('due_at', '<=', now())->orderBy('due_at')->orderBy('id')->limit(50)->pluck('id');
        $processed = 0;
        foreach ($ids as $id) {
            if ($this->deliver((int) $id)) {
                $processed++;
            }
        }

        return $processed;
    }

    private function deliver(int $id): bool
    {
        $lease = (string) Str::uuid();
        $delivery = DB::transaction(function () use ($id, $lease) {
            $row = DB::table('partner_webhook_deliveries')->where('id', $id)->whereIn('status', ['queued', 'sending'])
                ->where('due_at', '<=', now())->lockForUpdate()->first();
            if (! $row) {
                return null;
            }
            if ($row->attempts >= 5) {
                DB::table('partner_webhook_deliveries')->where('id', $id)->update(['status' => 'failed', 'lease' => null, 'updated_at' => now()]);

                return null;
            }
            DB::table('partner_webhook_deliveries')->where('id', $id)->update([
                'status' => 'sending', 'attempts' => $row->attempts + 1, 'lease' => $lease,
                'due_at' => now()->addMinutes(5), 'updated_at' => now(),
            ]);

            return $row;
        }, 3);
        if (! $delivery) {
            return false;
        }

        $subscription = DB::table('partner_webhook_subscriptions as s')->join('organizations as o', 'o.id', '=', 's.organization_id')
            ->where(['s.id' => $delivery->subscription_id, 's.organization_id' => $delivery->organization_id, 'o.status' => 'active'])
            ->whereNull('s.revoked_at')->first(['s.destination', 'o.slug']);
        $event = Event::query()->where('organization_id', $delivery->organization_id)->where('id', $delivery->event_id)->first();
        $status = 'cancelled';
        $http = null;
        if ($subscription && $event && $this->publicEvent($event)) {
            $status = 'queued';
            $destination = $this->destinations->transport($subscription->destination, $subscription->slug);
            if ($destination) {
                $body = json_encode([
                    'id' => $delivery->public_id, 'type' => 'event.published', 'organization' => $subscription->slug,
                    'event' => json_decode($delivery->event_snapshot, true, flags: JSON_THROW_ON_ERROR),
                ], JSON_THROW_ON_ERROR);
                $time = now()->getTimestamp();
                try {
                    $response = Http::timeout(5)->connectTimeout(2)->withoutRedirecting()
                        ->withOptions(['curl' => $destination['curl'], 'proxy' => '', 'verify' => true, 'progress' => static function ($total, $downloaded): void {
                            if ($total > 65536 || $downloaded > 65536) {
                                throw new \RuntimeException('Response size limit exceeded.');
                            }
                        }])
                        ->withHeaders(['X-UniPass-Event-Id' => $delivery->public_id, 'X-UniPass-Timestamp' => (string) $time,
                            'X-UniPass-Signature' => hash_hmac('sha256', $time.'.'.$body, $destination['secret'])])
                        ->withBody($body, 'application/json')->post($destination['url']);
                    $http = $response->status();
                    $status = $response->successful() ? 'delivered' : 'queued';
                    $response->toPsrResponse()->getBody()->close();
                } catch (\Throwable) {
                    // Do not persist remote bodies, URLs, request headers or exception messages.
                }
            }
        }
        if ($status === 'queued' && $delivery->attempts + 1 >= 5) {
            $status = 'failed';
        }
        DB::table('partner_webhook_deliveries')->where('id', $id)->where('lease', $lease)->update([
            'status' => $status, 'lease' => null, 'last_http_status' => $http,
            'due_at' => now()->addMinutes(2 ** $delivery->attempts), 'updated_at' => now(),
        ]);

        return true;
    }

    private function publicEvent(Event $event): bool
    {
        return $event->visibility === 'public' && in_array($event->status, ['published', 'registration_open', 'ongoing'], true)
            && $event->ends_at->isFuture();
    }
}
