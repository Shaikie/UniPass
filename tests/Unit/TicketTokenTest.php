<?php

use App\Domain\Checkin\TicketToken;

it('issues and verifies versioned ticket tokens', function () {
    config(['app.key' => 'base64:unipass-test-key']);
    $tokens = new TicketToken();
    $token = $tokens->issue('ticket-123');
    expect($tokens->verify($token))->toBe('ticket-123');
});

it('rejects tampered ticket tokens', function () {
    config(['app.key' => 'base64:unipass-test-key']);
    $tokens = new TicketToken();
    expect($tokens->verify('v1.ticket-123.invalid'))->toBeNull();
});
