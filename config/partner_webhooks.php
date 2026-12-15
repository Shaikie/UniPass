<?php

return [
    'enabled' => env('UNIPASS_PARTNER_WEBHOOKS_ENABLED', false),
    // JSON object keyed by approved destination alias. Keep signing keys in the secret manager.
    'destinations' => json_decode((string) env('UNIPASS_PARTNER_WEBHOOK_DESTINATIONS', '{}'), true) ?: [],
];
