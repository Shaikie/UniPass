<?php

use App\Domain\Payments\Abliner\AblinerClient;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'abliner.base_url' => 'https://abliner.net/api/v1',
        'abliner.api_key' => 'tsl_live_test_key',
        'abliner.webhook_secret' => 'whsec_test_secret',
        'abliner.callback_url' => 'https://unipass.example/webhooks/abliner',
        'abliner.redirect_url' => 'https://unipass.example/payments/return',
    ]);
});

it('signs the exact mobile deposit body and sends an idempotency key', function () {
    Http::fake([
        'abliner.net/api/v1/deposits' => Http::response([
            'status' => 'success',
            'data' => [
                'id' => 'tx_123',
                'type' => 'deposit',
                'flow' => 'push',
                'status' => 'pending',
                'amount' => 5000,
                'currency' => 'TZS',
                'method' => 'mobile',
                'payment_url' => null,
                'customer_reference' => 'UP-ORDER-123',
            ],
        ], 201),
    ]);

    $result = app(AblinerClient::class)->createDeposit(500000, [
        'method' => 'mobile',
        'currency' => 'TZS',
        'phone' => '0712345678',
        'reference' => 'UP-ORDER-123',
        'idempotency_key' => 'payment-123',
    ]);

    expect($result['status'])->toBe('pending')
        ->and($result['id'])->toBe('tx_123');

    Http::assertSent(function ($request) {
        $body = $request->body();
        $timestamp = $request->header('x-abliner-timestamp')[0] ?? '';
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_test_secret');

        return str_ends_with($request->url(), '/api/v1/deposits')
            && $request->hasHeader('Authorization', 'Bearer tsl_live_test_key')
            && $request->hasHeader('Idempotency-Key', 'payment-123')
            && $request->hasHeader('x-abliner-signature', $expected)
            && $request['amount'] === 5000
            && $request['phone'] === '255712345678'
            && $request['reference'] === 'UP-ORDER-123';
    });
});

it('returns transaction lists from Abliner without assuming data is an object', function () {
    Http::fake([
        'abliner.net/api/v1/transactions*' => Http::response([
            'status' => 'success',
            'data' => [
                ['id' => 'tx_1', 'status' => 'pending'],
                ['id' => 'tx_2', 'status' => 'completed'],
            ],
        ]),
    ]);

    $transactions = app(AblinerClient::class)->transactions();

    expect($transactions)->toHaveCount(2)
        ->and($transactions[1]['status'])->toBe('completed');
});

it('verifies Abliner webhook signatures against the raw body and timestamp', function () {
    $timestamp = (string) now()->timestamp;
    $body = json_encode([
        'id' => 'evt_123',
        'event' => 'transaction.completed',
        'data' => [
            'id' => 'tx_123',
            'type' => 'deposit',
            'amount' => 5000,
            'amount_cents' => 500000,
            'currency' => 'TZS',
            'status' => 'completed',
            'reference' => 'ABL123',
            'customer_reference' => 'UP-ORDER-123',
        ],
    ], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_test_secret');

    $event = app(AblinerClient::class)->verifyWebhook($body, $signature, $timestamp);

    expect($event)->not->toBeNull()
        ->and($event['id'])->toBe('evt_123')
        ->and($event['data']['customer_reference'])->toBe('UP-ORDER-123');
});

it('rejects an invalid Abliner webhook signature', function () {
    $body = json_encode([
        'id' => 'evt_123',
        'event' => 'transaction.completed',
        'data' => ['id' => 'tx_123'],
    ], JSON_THROW_ON_ERROR);

    expect(app(AblinerClient::class)->verifyWebhook($body, str_repeat('0', 64), (string) now()->timestamp))
        ->toBeNull();
});
