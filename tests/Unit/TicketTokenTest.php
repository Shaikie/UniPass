<?php

use App\Domain\Checkin\TicketToken;

it('issues and verifies versioned ticket tokens', function () {
    $tokens = new TicketToken('unipass-test-key');
    $token = $tokens->issue('ticket-123');
    expect($tokens->verify($token))->toBe('ticket-123');
});

it('rejects tampered ticket tokens', function () {
    $tokens = new TicketToken('unipass-test-key');
    expect($tokens->verify('v1.ticket-123.invalid'))->toBeNull();
});
