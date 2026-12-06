<?php
namespace App\Domain\Checkin;

final class TicketToken
{
    public function issue(string $publicId): string
    {
        $version = 'v1';
        $signature = hash_hmac('sha256', $publicId, (string) config('app.key'));
        return $version.'.'.$publicId.'.'.$signature;
    }

    public function verify(string $token): ?string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'v1' || $parts[1] === '' || !hash_equals(hash_hmac('sha256', $parts[1], (string) config('app.key')), $parts[2])) return null;
        return $parts[1];
    }
}
