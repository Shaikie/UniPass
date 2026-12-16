<?php

namespace App\Domain\Payments;

final class SandboxGateway implements PaymentGateway
{
    private function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox';
    }

    private function reference(int $amountMinor, string $currency, string $idempotencyKey): string
    {
        return 'SBX2-'.strtoupper(substr(hash('sha256', $currency.':'.$amountMinor.':'.$idempotencyKey), 0, 32));
    }

    /** @return array{provider: string, reference: string, status: string, amount_minor: int, currency: string} */
    public function initiate(int $amountMinor, string $currency, string $idempotencyKey): array
    {
        abort_unless($this->enabled(), 503, __('Payments are not configured.'));
        abort_unless($amountMinor >= 0 && $currency === 'TZS' && $idempotencyKey !== '', 422, __('Invalid sandbox amount or currency.'));

        return [
            'provider' => 'sandbox',
            'reference' => $this->reference($amountMinor, $currency, $idempotencyKey),
            'status' => 'confirmed',
            'amount_minor' => $amountMinor,
            'currency' => $currency,
        ];
    }

    public function confirmed(string $reference, int $amountMinor, string $currency, string $idempotencyKey): bool
    {
        if (! $this->enabled() || $amountMinor < 0 || $currency !== 'TZS' || $idempotencyKey === '') {
            return false;
        }
        // Historical, locally generated references are matched to their persisted key exactly.
        $legacy = 'SBX-'.strtoupper(substr(hash('sha256', $idempotencyKey), 0, 18));

        return hash_equals($this->reference($amountMinor, $currency, $idempotencyKey), $reference) || hash_equals($legacy, $reference);
    }

    public function refund(string $reference, int $amountMinor, string $currency, string $paymentKey, string $refundKey, ?int $originalAmount = null): ?string
    {
        $originalAmount ??= $amountMinor;
        if ($refundKey === '' || $amountMinor < 1 || $amountMinor > $originalAmount || ! $this->confirmed($reference, $originalAmount, $currency, $paymentKey)) {
            return null;
        }

        return 'SBXR-'.strtoupper(substr(hash('sha256', $reference.':'.$refundKey.($amountMinor === $originalAmount ? '' : ':'.$amountMinor)), 0, 32));
    }

    /** @return array{id: string, reference: string, type: 'payment.confirmed'|'payment.failed', amount_minor: int, currency: string}|null */
    public function verifyWebhook(string $body, string $signature, int $timestamp): ?array
    {
        $secret = config('unipass.sandbox_webhook_secret');
        if (! $this->enabled() || ! is_string($secret) || strlen($secret) < 32 || abs(now()->getTimestamp() - $timestamp) > 300
            || strlen($body) > 16384 || ! preg_match('/^[a-f0-9]{64}$/D', $signature)
            || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$body, $secret), $signature)) {
            return null;
        }
        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $event['id'])
            || ! is_string($event['reference'] ?? null) || ! preg_match('/^SBX2-[A-F0-9]{32}$/D', $event['reference'])
            || ! in_array($event['type'] ?? null, ['payment.confirmed', 'payment.failed'], true)
            || ! is_int($event['amount_minor'] ?? null) || $event['amount_minor'] < 0 || ($event['currency'] ?? null) !== 'TZS') {
            return null;
        }

        return array_intersect_key($event, array_flip(['id', 'reference', 'type', 'amount_minor', 'currency']));
    }
}
