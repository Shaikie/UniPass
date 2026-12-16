<?php

namespace App\Domain\Notifications;

final class DisabledNoticeChannel implements NoticeChannel
{
    public function deliver(string $destination, string $message, string $idempotencyKey): bool
    {
        return false;
    }
}
