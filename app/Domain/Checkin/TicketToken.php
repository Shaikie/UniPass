<?php

namespace App\Domain\Checkin;

final class TicketToken
{
    public function __construct(private ?string $key = null) {}

    public function issue(string $publicId): string
    {
        $version = 'v1';
        $signature = hash_hmac('sha256', $publicId, $this->key());

        return $version.'.'.$publicId.'.'.$signature;
    }

    public function verify(string $token): ?string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'v1' || $parts[1] === '' || ! hash_equals(hash_hmac('sha256', $parts[1], $this->key()), $parts[2])) {
            return null;
        }

        return $parts[1];
    }

    private function key(): string
    {
        return $this->key ?? (function_exists('config') ? (string) config('app.key') : '');
    }
}
