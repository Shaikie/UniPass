<?php

namespace App\Domain\Payments;

final class SandboxGateway
{
    private function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox';
    }

    public function initiate(int $amountMinor, string $currency, string $idempotencyKey): array
    {
        abort_unless($this->enabled(), 503, 'Payments are not configured.');

        return ['provider' => 'sandbox', 'reference' => 'SBX-'.strtoupper(substr(hash('sha256', $idempotencyKey), 0, 18)), 'status' => 'confirmed', 'amount_minor' => $amountMinor, 'currency' => $currency];
    }

    public function verify(string $reference, int $amountMinor, string $currency): bool
    {
        return $this->enabled() && str_starts_with($reference, 'SBX-') && $amountMinor >= 0 && strlen($currency) === 3;
    }
}
