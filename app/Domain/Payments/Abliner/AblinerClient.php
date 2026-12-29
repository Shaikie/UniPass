<?php

namespace App\Domain\Payments\Abliner;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class AblinerClient
{
    public function balance(): array
    {
        return $this->get('/balance');
    }

    /**
     * Amounts inside UniPass are stored in minor units; Abliner expects whole currency units.
     *
     * @param array{method: 'mobile'|'card', currency: string, phone?: string, reference: string, idempotency_key: string, callback_url?: string, redirect_url?: string} $options
     */
    public function createDeposit(int $amountMinor, array $options): array
    {
        if ($amountMinor < 1 || $amountMinor % 100 !== 0) {
            throw new InvalidArgumentException('Abliner accepts whole currency units only.');
        }

        $method = $options['method'] ?? '';
        if (! in_array($method, ['mobile', 'card'], true)) {
            throw new InvalidArgumentException('Unsupported Abliner deposit method.');
        }

        if ($method === 'mobile' && empty($options['phone'])) {
            throw new InvalidArgumentException('A phone number is required for Mobile Money.');
        }

        $payload = [
            'amount' => intdiv($amountMinor, 100),
            'method' => $method,
            'currency' => $options['currency'] ?? 'TZS',
            'reference' => $options['reference'],
            'callback_url' => $options['callback_url'] ?? config('abliner.callback_url'),
        ];

        if ($method === 'mobile') {
            $payload['phone'] = $this->normalizePhone((string) $options['phone']);
        }

        $redirect = $options['redirect_url'] ?? config('abliner.redirect_url');
        if ($method === 'card' && is_string($redirect) && $redirect !== '') {
            $payload['redirect_url'] = $redirect;
        }

        if (! is_string($payload['reference']) || $payload['reference'] === '' || strlen($payload['reference']) > 120) {\n            throw new InvalidArgumentException('A unique customer payment reference is required.');\n        }\n\n        if (! is_string($payload['callback_url']) || ! str_starts_with($payload['callback_url'], 'https://')) {
            throw new InvalidArgumentException('A public HTTPS Abliner callback URL is required.');
        }

        $key = (string) ($options['idempotency_key'] ?? '');
        if ($key === '') {
            throw new InvalidArgumentException('An idempotency key is required.');
        }

        // Sign the exact serialized body sent to Abliner. Never re-encode after signing.
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $this->webhookSecret());

        $response = $this->request()
            ->withHeaders([
                'Idempotency-Key' => $key,
                'x-abliner-timestamp' => $timestamp,
                'x-abliner-signature' => $signature,
            ])
            ->withBody($body, 'application/json')
            ->post($this->url('/deposits'));

        return $this->unwrap($response);
    }

    /**
     * Create an Abliner control number. Partial bills must never be treated as paid
     * until a completed event confirms the full bill amount.
     *
     * @param array{description: string, reference: string, payment_mode?: 'EXACT'|'PARTIAL', customer_name?: string, institution_name?: string} $options
     */
    public function createControlNumber(int $amountMinor, array $options): array
    {
        if ($amountMinor < 50000 || $amountMinor % 100 !== 0) {
            throw new InvalidArgumentException('Control numbers require at least TZS 500 in whole units.');
        }

        $payload = [
            'amount' => intdiv($amountMinor, 100),
            'description' => $options['description'],
            'reference' => $options['reference'],
            'payment_mode' => $options['payment_mode'] ?? 'EXACT',
        ];

        foreach (['customer_name', 'institution_name'] as $field) {
            if (! empty($options[$field])) {
                $payload[$field] = $options[$field];
            }
        }

        return $this->post('/control-numbers', $payload);
    }

    public function transaction(array $filters): array
    {
        return $this->get('/transactions', $filters);
    }

    public function transactions(int $limit = 50): array
    {
        return $this->get('/transactions', ['limit' => min(max($limit, 1), 100)]);
    }

    public function withdraw(array $payload, string $idempotencyKey): array
    {
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('An idempotency key is required.');
        }

        return $this->request()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post($this->url('/withdrawals'), $payload)
            ->then(fn (Response $response) => $this->unwrap($response));
    }

    /**
     * Verify the exact raw request body. Caller must persist event IDs and process
     * each event transactionally/idempotently before acknowledging it.
     */
    public function verifyWebhook(string $rawBody, ?string $signature, ?string $timestamp): ?array
    {
        if (! is_string($signature) || ! preg_match('/^[a-f0-9]{64}$/D', $signature)
            || ! is_string($timestamp) || ! preg_match('/^\d{10}$/D', $timestamp)
            || abs(now()->timestamp - (int) $timestamp) > 300
            || strlen($rawBody) > 65536) {
            return null;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $this->webhookSecret());
        if (! hash_equals($expected, $signature)) {
            return null;
        }

        try {
            $event = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($event) || ! is_string($event['id'] ?? null)
            || ! is_string($event['event'] ?? null) || ! is_array($event['data'] ?? null)) {
            return null;
        }

        $allowed = [
            'transaction.completed', 'transaction.failed', 'transaction.in_progress',
            'withdrawal.completed', 'withdrawal.failed', 'checkout.paid',
        ];

        if (! in_array($event['event'], $allowed, true)) {
            return null;
        }

        return $event;
    }

    private function get(string $path, array $query = []): array
    {
        return $this->unwrap($this->request()->get($this->url($path), $query));
    }

    private function post(string $path, array $payload): array
    {
        return $this->unwrap($this->request()->post($this->url($path), $payload));
    }

    private function request(): PendingRequest
    {
        $key = config('abliner.api_key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Abliner API credentials are not configured.');
        }

        return Http::acceptJson()
            ->asJson()
            ->withToken($key)
            ->connectTimeout(max(1, (int) config('abliner.connect_timeout', 5)))
            ->timeout(max(1, (int) config('abliner.timeout', 20)));
    }

    private function unwrap(Response $response): array
    {
        $response->throw();
        $body = $response->json();

        if (! is_array($body) || ($body['status'] ?? null) !== 'success' || ! array_key_exists('data', $body) || ! is_array($body['data'])) {
            throw new RuntimeException('Abliner returned an unexpected response.');
        }

        return $body['data'];
    }

    private function url(string $path): string
    {
        return rtrim((string) config('abliner.base_url'), '/').'/'.ltrim($path, '/');
    }

    private function webhookSecret(): string
    {
        $secret = config('abliner.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException('Abliner webhook signing secret is not configured.');
        }

        return $secret;
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '0')) {
            $digits = '255'.substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $digits = '255'.$digits;
        }

        if (! preg_match('/^255\d{9}$/D', $digits)) {
            throw new InvalidArgumentException('Use a valid Tanzanian Mobile Money number.');
        }

        return $digits;
    }
}
