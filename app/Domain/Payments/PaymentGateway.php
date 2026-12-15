<?php

namespace App\Domain\Payments;

interface PaymentGateway
{
    /** @return array{provider: string, reference: string, status: string, amount_minor: int, currency: string} */
    public function initiate(int $amountMinor, string $currency, string $idempotencyKey): array;

    public function confirmed(string $reference, int $amountMinor, string $currency, string $idempotencyKey): bool;

    public function refund(string $reference, int $amountMinor, string $currency, string $paymentKey, string $refundKey, ?int $originalAmount = null): ?string;

    /** @return array{id: string, reference: string, type: 'payment.confirmed'|'payment.failed', amount_minor: int, currency: string}|null */
    public function verifyWebhook(string $body, string $signature, int $timestamp): ?array;
}
