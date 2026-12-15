<?php

namespace App\Domain\Notifications;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EssentialNotices
{
    public function receipt(?int $user, int $organization, string $kind, string $reference, int $amount, string $currency): void
    {
        if ($user === null) {
            return;
        }
        $this->publish($user, $organization, 'financial', $kind.':'.$reference,
            ucfirst($kind).' confirmed', "Sandbox reference: $reference. Total: $currency $amount. No real money was charged.");
    }

    public function security(int $user, string $eventId, string $title, string $body): void
    {
        $this->publish($user, null, 'security', $eventId, $title, $body);
    }

    private function publish(int $user, ?int $organization, string $type, string $key, string $title, string $body): void
    {
        DB::transaction(function () use ($user, $organization, $type, $key, $title, $body) {
            $id = (string) Str::uuid();
            $now = now();
            $created = DB::table('notifications')->insertOrIgnore([
                'id' => $id, 'user_id' => $user, 'organization_id' => $organization, 'event_key' => hash('sha256', "$user:$organization:$type:$key"),
                'type' => $type, 'title' => $title, 'body' => $body, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($created && SandboxNoticeMailer::enabled()) {
                DB::table('notice_email_outbox')->insert(['notification_id' => $id, 'created_at' => $now, 'updated_at' => $now]);
            }
        }, 3);
    }
}
