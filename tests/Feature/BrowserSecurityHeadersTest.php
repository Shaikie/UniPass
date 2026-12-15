<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('enforces an application CSP without allowing arbitrary scripts or frames', function () {
    config(['unipass.security_headers.enforce_csp' => true]);
    $response = $this->withoutVite()->get('/login')->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY');
    $policy = $response->headers->get('Content-Security-Policy');
    expect($policy)->toContain("script-src 'self' 'nonce-", "frame-ancestors 'none'", "object-src 'none'", "worker-src 'self'")
        ->and($policy)->not->toContain("script-src 'unsafe-inline'");
});
