<?php

return [
    'payment_mode' => env('UNIPASS_PAYMENT_MODE', 'disabled'),
    'sandbox_webhook_secret' => env('UNIPASS_SANDBOX_WEBHOOK_SECRET'),
    'demo_seed' => env('UNIPASS_DEMO_SEED', false),
];
