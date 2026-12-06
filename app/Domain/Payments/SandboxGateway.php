<?php
namespace App\Domain\Payments;

final class SandboxGateway
{
    public function initiate(int $amountMinor, string $currency, string $idempotencyKey): array
    {
        return ['provider' => 'sandbox', 'reference' => 'SBX-'.strtoupper(substr(hash('sha256', $idempotencyKey), 0, 18)), 'status' => 'confirmed', 'amount_minor' => $amountMinor, 'currency' => $currency];
    }
    public function verify(string $reference, int $amountMinor, string $currency): bool
    {
        return str_starts_with($reference, 'SBX-') && $amountMinor >= 0 && strlen($currency) === 3;
    }
}
