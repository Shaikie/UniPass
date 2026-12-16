<?php

namespace App\Domain\Notifications;

use App\Models\UserNotification;
use Carbon\Carbon;

final class NoticeText
{
    /** @return array{title:string, body:string} */
    public static function translate(string $type, string $title, string $body, string $locale): array
    {
        if ($locale !== 'sw') {
            return ['title' => $title, 'body' => $body];
        }

        if ($type === 'financial' && in_array($title, ['Ticket payment confirmed', 'Contribution confirmed'], true)
            && preg_match('/\ASandbox reference: ([0-9A-HJKMNP-TV-Z]{26})\. Total: ([A-Z]{3}) ([0-9]+)\. No real money was charged\.\z/', $body, $match) === 1) {
            return [
                'title' => __($title, [], $locale),
                'body' => __('Sandbox reference: :reference. Total: :currency :amount. No real money was charged.', [
                    'reference' => $match[1], 'currency' => $match[2], 'amount' => $match[3],
                ], $locale),
            ];
        }

        $security = [
            'Password changed' => 'Your UniPass password was reset. If you did not request this, contact university support.',
            'Two-step verification enabled' => 'Two-step verification was enabled. If you did not make this change, contact university support.',
        ];
        if ($type === 'security' && ($security[$title] ?? null) === $body) {
            return ['title' => __($title, [], $locale), 'body' => __($body, [], $locale)];
        }

        return ['title' => $title, 'body' => $body];
    }

    /** @return array{id:string, type:string, title:string, body:string, organization_id:int|null, created_at:Carbon|null, read_at:Carbon|null} */
    public static function forDisplay(UserNotification $notice): array
    {
        return ['id' => $notice->id, 'type' => $notice->type,
            ...self::translate($notice->type, $notice->title, $notice->body, app()->getLocale()),
            'organization_id' => $notice->organization_id, 'created_at' => $notice->created_at, 'read_at' => $notice->read_at];
    }
}
