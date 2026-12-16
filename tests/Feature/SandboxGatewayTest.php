<?php

use App\Domain\Payments\PaymentGateway;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('verifies the exact sandbox reference, amount, currency and key and refunds deterministically', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $gateway = app(PaymentGateway::class);
    $payment = $gateway->initiate(2500, 'TZS', 'example-checkout');
    expect($gateway->confirmed($payment['reference'], 2500, 'TZS', 'example-checkout'))->toBeTrue()
        ->and($gateway->confirmed($payment['reference'], 2501, 'TZS', 'example-checkout'))->toBeFalse()
        ->and($gateway->confirmed($payment['reference'], 2500, 'USD', 'example-checkout'))->toBeFalse()
        ->and($gateway->confirmed($payment['reference'], 2500, 'TZS', 'other-checkout'))->toBeFalse()
        ->and($gateway->confirmed('SBX-ANY', 2500, 'TZS', 'example-checkout'))->toBeFalse()
        ->and($gateway->refund($payment['reference'], 2500, 'TZS', 'example-checkout', 'refund-1'))
        ->toBe($gateway->refund($payment['reference'], 2500, 'TZS', 'example-checkout', 'refund-1'));
    config(['unipass.payment_mode' => 'disabled']);
    expect(fn () => $gateway->initiate(2500, 'TZS', 'example-checkout'))->toThrow(HttpException::class);
});

it('checks signatures, amount format and timestamp before accepting a simulator payload', function () {
    $secret = str_repeat('test', 10);
    config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_webhook_secret' => $secret]);
    $gateway = app(PaymentGateway::class);
    $data = [
        'id' => 'webhook-1', 'reference' => $gateway->initiate(2500, 'TZS', 'example-checkout')['reference'],
        'type' => 'payment.confirmed', 'currency' => 'TZS', 'amount_minor' => 2500,
    ];
    $body = json_encode($data);
    $now = now()->getTimestamp();
    $correct = hash_hmac('sha256', $now.'.'.$body, $secret);
    $stale = hash_hmac('sha256', ($now - 301).'.'.$body, $secret);
    expect($gateway->verifyWebhook($body, $correct, $now))->toBe($data)
        ->and($gateway->verifyWebhook($body, $stale, $now - 301))->toBeNull()
        ->and($gateway->verifyWebhook($body.' ', $correct, $now))->toBeNull()
        ->and($gateway->verifyWebhook($body, str_repeat('0', 64), $now))->toBeNull();
});
