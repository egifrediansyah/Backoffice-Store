<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'whatsapp' => [
        'driver' => env('WA_DRIVER', 'starsender'),
        'admin_phones' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ADMIN_WHATSAPP_PHONES', ''))
        ))),
        'bot_auto_resume_minutes' => (int) env('BOT_AUTO_RESUME_MINUTES', 120),
        'id_check_max_attempts' => (int) env('BOT_ID_CHECK_MAX_ATTEMPTS', 5),
        'id_check_decay_minutes' => (int) env('BOT_ID_CHECK_DECAY_MINUTES', 15),
    ],

    'baileys' => [
        'base_url' => env('BAILEYS_BASE_URL', 'http://127.0.0.1:3100'),
        'secret' => env('BAILEYS_SECRET', ''),
        'webhook_secret' => env('BAILEYS_WEBHOOK_SECRET', ''),
        'bot_phone' => env('BAILEYS_BOT_PHONE', ''),
        'default_delay' => (int) env('BAILEYS_DEFAULT_DELAY', 1),
    ],

    'starsender' => [
        'base_url' => env('STARSENDER_BASE_URL', 'https://api.starsender.online'),
        'api_key' => env('STARSENDER_API_KEY'),
        'bot_phone' => env('STARSENDER_BOT_PHONE'),
        'webhook_secret' => env('STARSENDER_WEBHOOK_SECRET'),
        'default_delay' => (int) env('STARSENDER_DEFAULT_DELAY', 1),
    ],

    'payment' => [
        'driver' => env('PAYMENT_DRIVER', 'tripay'),
        'manual_qr_path' => env('MANUAL_QRIS_PATH', 'images/qris-mystre.jpg'),
        'manual_qr_url' => env('MANUAL_QRIS_URL'),
        'expiry_minutes' => (int) env('MANUAL_QRIS_EXPIRY_MINUTES', 15),
        'manual_unique_code' => (bool) env('MANUAL_QRIS_UNIQUE_CODE', false),
        'manual_unique_code_max' => (int) env('MANUAL_QRIS_UNIQUE_CODE_MAX', 299),
        'mutation_secret' => env('QRIS_MUTATION_SECRET', ''),
    ],

    'fintar_sandbox' => [
        'enabled' => (bool) env('FINTAR_SANDBOX_ENABLED', false),
        'api_key' => env('FINTAR_SANDBOX_API_KEY'),
        'webhook_secret' => env('FINTAR_SANDBOX_WEBHOOK_SECRET'),
        'phone' => env('FINTAR_SANDBOX_PHONE'),
    ],

    'tripay' => [
        'base_url' => env('TRIPAY_SANDBOX', true)
            ? 'https://tripay.co.id/api-sandbox'
            : 'https://tripay.co.id/api',
        'api_key' => env('TRIPAY_API_KEY'),
        'private_key' => env('TRIPAY_PRIVATE_KEY'),
        'merchant_code' => env('TRIPAY_MERCHANT_CODE'),
        'default_method' => env('TRIPAY_DEFAULT_METHOD', 'QRIS'),
        'expiry_minutes' => (int) env('TRIPAY_EXPIRY_MINUTES', 15),
    ],

    'vipayment' => [
        'base_url' => env('VIPAYMENT_BASE_URL', 'https://vip-reseller.co.id/api'),
        'api_id' => env('VIPAYMENT_API_ID'),
        'api_key' => env('VIPAYMENT_API_KEY'),
        'price_tier' => env('VIPAYMENT_PRICE_TIER', 'auto'),
        'webhook_allowed_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('VIPAYMENT_WEBHOOK_ALLOWED_IPS', ''))
        ))),
        'check_nickname' => (bool) env('VIPAYMENT_CHECK_NICKNAME', true),
        'use_region_api' => (bool) env('VIPAYMENT_USE_REGION_API', false),
        'nickname_cache_minutes' => (int) env('MLBB_NICKNAME_CACHE_MINUTES', 60),
        'check_region' => (bool) env('VIPAYMENT_CHECK_REGION', true),
        'region_checker_url' => env('MLBB_REGION_CHECKER_URL', 'https://api.isan.eu.org/nickname/ml'),
        'allowed_regions' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('MLBB_ALLOWED_REGIONS', 'Indonesia'))
        ))),
    ],

    'gemini' => [
        'enabled' => (bool) env('GEMINI_ENABLED', true),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
    ],

];
