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

    // Which gateway sends SMS: "speso" (production) or "log" (development and tests).
    'sms_provider' => env('SMS_PROVIDER', 'log'),

    // Speso business SMS API, same account as jhs_portal.
    'speso' => [
        'api_key' => env('SPESO_API_KEY'),
        'sender_id' => env('SPESO_SMS_SENDER_ID', 'OTISAM'),
        'base_url' => env('SPESO_BASE_URL', 'https://business.speso.co/api/v1'),
    ],

    // Paystack. Keys live in .env only; never in the database or front-end code.
    'paystack' => [
        'public_key' => env('PAYSTACK_PUBLIC_KEY'),
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
        // Optional allowlist of webhook source IPs (comma separated). Empty = signature check only.
        'webhook_ips' => array_filter(array_map('trim', explode(',', (string) env('PAYSTACK_WEBHOOK_IPS', '')))),
        // Paystack requires an email; students without one get user{id}@this domain on the transaction.
        'placeholder_email_domain' => env('PAYSTACK_PLACEHOLDER_EMAIL_DOMAIN', 'students.otisam.app'),
    ],

    // Zoom Server-to-Server OAuth app: live lessons are made under one Zoom account of the school.
    'zoom' => [
        'account_id' => env('ZOOM_ACCOUNT_ID'),
        'client_id' => env('ZOOM_CLIENT_ID'),
        'client_secret' => env('ZOOM_CLIENT_SECRET'),
        'host_user' => env('ZOOM_HOST_USER', 'me'),
    ],

    // Google Calendar API (for Meet links): one Google account of the school; see docs/LIVE_LESSONS.md.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'refresh_token' => env('GOOGLE_REFRESH_TOKEN'),
        'calendar_id' => env('GOOGLE_CALENDAR_ID', 'primary'),
    ],

    // YouTube Data API key (optional). Without it, channel imports read the public RSS feed,
    // which only lists the latest 15 uploads. Lives in .env only.
    'youtube' => [
        'key' => env('YOUTUBE_API_KEY'),
    ],

];
