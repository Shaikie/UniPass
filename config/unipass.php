<?php

return [
    'security_headers' => [
        'enforce_csp' => env('UNIPASS_ENFORCE_CSP', env('APP_ENV') === 'production'),
    ],
    'runtime_heartbeat' => env('UNIPASS_RUNTIME_HEARTBEAT', false),
    'market_sandbox_checkout' => env('UNIPASS_MARKET_SANDBOX_CHECKOUT', false),
    'sandbox_notice_email' => env('UNIPASS_SANDBOX_NOTICE_EMAIL', false),
    'payment_mode' => env('UNIPASS_PAYMENT_MODE', 'disabled'),
    'sandbox_async_tickets' => env('UNIPASS_SANDBOX_ASYNC_TICKETS', false),
    'sandbox_recurring_contributions' => env('UNIPASS_SANDBOX_RECURRING_CONTRIBUTIONS', false),
    'sandbox_async_contributions' => env('UNIPASS_SANDBOX_ASYNC_CONTRIBUTIONS', false),
    'sandbox_webhook_secret' => env('UNIPASS_SANDBOX_WEBHOOK_SECRET'),
    'require_staff_mfa' => env('UNIPASS_REQUIRE_STAFF_MFA', false),
    'demo_seed' => env('UNIPASS_DEMO_SEED', false),
];
