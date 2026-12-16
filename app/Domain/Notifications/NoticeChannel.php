<?php

namespace App\Domain\Notifications;

/** Future SMS or push adapter. Use only verified, consented destinations. */
interface NoticeChannel
{
    public function deliver(string $destination, string $message, string $idempotencyKey): bool;
}
