<?php

namespace App\Domain\Payments;

interface PaymentGateway
{
    public function initiate(int $amountMinor, string $currency, string $idempotencyKey): array;

    public function confirmed(string $reference, int $amountMinor, string $currency, string $idempotencyKey): bool;

    public function refund(string $reference, int $amountMinor, string $currency, string $paymentKey, string $refundKey): ?string;

    public function verifyWebhook(string $body, string $signature, int $timestamp): ?array;
}
