<?php

return [
    'base_url' => env('ABLINER_API_BASE_URL', 'https://abliner.net/api/v1'),
    'api_key' => env('ABLINER_API_KEY'),
    'webhook_secret' => env('ABLINER_WEBHOOK_SECRET'),
    'callback_url' => env('ABLINER_CALLBACK_URL'),
    'redirect_url' => env('ABLINER_REDIRECT_URL'),
    'connect_timeout' => (int) env('ABLINER_CONNECT_TIMEOUT', 5),
    'timeout' => (int) env('ABLINER_TIMEOUT', 20),
];
