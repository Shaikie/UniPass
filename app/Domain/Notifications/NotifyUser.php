<?php

namespace App\Domain\Notifications;

use App\Models\UserNotification;
use Illuminate\Support\Facades\DB;

final class NotifyUser
{
    /** @param array<string, mixed> $data */
    public function send(int $userId, string $type, string $title, string $body, ?int $organizationId = null, array $data = []): UserNotification
    {
        $mandatory = in_array($type, ['security', 'financial'], true);
        $setting = DB::table('notification_preferences')->where('user_id', $userId)->where('channel', 'in_app')->value('enabled');
        $enabled = $mandatory || $setting === null || (bool) $setting;
        if (! $enabled) {
            throw new \RuntimeException('In-app notifications are disabled for this user.');
        }

        return UserNotification::create(['user_id' => $userId, 'organization_id' => $organizationId, 'type' => $type, 'title' => $title, 'body' => $body, 'data' => $data]);
    }

    public function markRead(int $userId, string $notificationId): void
    {
        UserNotification::query()->whereKey($notificationId)->where('user_id', $userId)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function setPreference(int $userId, string $channel, bool $enabled): void
    {
        if (! in_array($channel, ['in_app', 'email', 'sms', 'push'], true)) {
            throw new \InvalidArgumentException('Unsupported notification channel.');
        }
        DB::table('notification_preferences')->updateOrInsert(['user_id' => $userId, 'channel' => $channel], ['enabled' => $enabled, 'updated_at' => now(), 'created_at' => now()]);
    }
}
