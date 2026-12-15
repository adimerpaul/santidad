<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'baneco' => [
        'base_url' => env('BANECO_BASE_URL', 'https://apimktdesa.baneco.com.bo/ApiGateway'),
        'aes_key' => env('BANECO_AES_KEY'),
        'username' => env('BANECO_USERNAME'),
        'password' => env('BANECO_PASSWORD'),
        'account_credit' => env('BANECO_ACCOUNT_CREDIT'),
        'branch_code' => env('BANECO_BRANCH_CODE'),
    ],

    'publicidad' => ['socket_url' => env('SOCKET_SERVER_URL')],
    'support_realtime' => [
        'url' => env('SOCKET_SERVER_URL'),
        'secret' => env('SUPPORT_SOCKET_SECRET'),
    ],

    'messenger_webhook' => [
        'verify_token' => env('MESSENGER_VERIFY_TOKEN'),
        'app_secret' => env('MESSENGER_APP_SECRET'),
        'page_id' => env('MESSENGER_PAGE_ID'),
        'page_access_token' => env('MESSENGER_PAGE_ACCESS_TOKEN'),
    ],

    'whatsapp_webhook' => [
        'central_number' => env('WHATSAPP_CENTRAL_NUMBER', '59178882352'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'test_phone_number_id' => env('WHATSAPP_TEST_PHONE_NUMBER_ID'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v25.0'),
        'bot_enabled' => env('WHATSAPP_BOT_ENABLED', false),
        'catalog_price_channel' => env('WHATSAPP_CATALOG_PRICE_CHANNEL'),
        'public_delivery' => env('WHATSAPP_PUBLIC_DELIVERY'),
        'public_pagos' => env('WHATSAPP_PUBLIC_PAGOS'),
        'context_hours' => env('WHATSAPP_CONTEXT_HOURS', 48),
    ],

    'whatsapp_ai' => [
        'transport' => env('WHATSAPP_AI_TRANSPORT', 'cloudflare_queue'),
        'worker_url' => env('CLOUDFLARE_WORKER_URL'),
        'shared_secret' => env('CLOUDFLARE_WORKER_SHARED_SECRET'),
        'dispatch_timeout' => env('CLOUDFLARE_DISPATCH_TIMEOUT', 2),
        'fallback_model' => env('CLOUDFLARE_AI_FALLBACK_MODEL', ''),
        'max_model_calls' => env('AI_MAX_MODEL_CALLS', 3),
        'enabled' => env('AI_ENABLED', false),
        'provider' => env('AI_PROVIDER', 'cloudflare'),
        'model' => env('CLOUDFLARE_AI_MODEL', '@cf/openai/gpt-oss-120b'),
        'daily_neurons' => env('CLOUDFLARE_AI_DAILY_NEURONS', 10000),
        'reserve_neurons' => env('CLOUDFLARE_AI_RESERVE_NEURONS', 100),
    ],

];
