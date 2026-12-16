<?php

namespace App\Domain\Notifications;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

final class SandboxNoticeMailer
{
    public static function enabled(): bool
    {
        // Hard boundary: not even a misconfigured 'log' mailer may send network mail.
        return app()->environment(['local', 'testing']) && config('unipass.sandbox_notice_email')
            && config('mail.mailers.log.transport') === 'log';
    }

    public function drain(int $limit = 100): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $ids = DB::table('notice_email_outbox')->whereNull('delivered_at')->orderBy('id')->limit($limit)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += (int) DB::transaction(function () use ($id) {
                $entry = DB::table('notice_email_outbox')->where('id', $id)->whereNull('delivered_at')->lockForUpdate()->first();
                if (! $entry) {
                    return false;
                }
                $notice = DB::table('notifications as n')->join('users as u', 'u.id', '=', 'n.user_id')
                    ->where('n.id', $entry->notification_id)->whereIn('n.type', ['financial', 'security'])
                    ->first(['n.type', 'n.title', 'n.body', 'u.email']);
                if ($notice) {
                    $sw = NoticeText::translate($notice->type, $notice->title, $notice->body, 'sw');
                    $body = $sw['body'] === $notice->body ? $notice->body
                        : $notice->body."\n\n".$sw['title']."\n".$sw['body'];
                    Mail::mailer('log')->raw($body, function ($message) use ($notice, $entry) {
                        $message->to($notice->email)->subject('[UniPass sandbox] '.$notice->title);
                        $message->getSymfonyMessage()->getHeaders()->addTextHeader('X-UniPass-Notice', $entry->notification_id);
                    });
                }
                DB::table('notice_email_outbox')->where('id', $id)->update(['delivered_at' => now(), 'updated_at' => now()]);

                return true;
            });
        }

        return $count;
    }
}
