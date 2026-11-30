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

    /*
    | WhatsApp (Meta Cloud API). Secrets come from the environment only.
    | verify_token: the value typed in Meta's "Verify token" field for the
    | callback URL; Meta sends it back during webhook verification.
    */
    /*
    | Inbound email (Resend receiving). Clients forward chosen emails to
    | <business>-<random>@<domain>; Resend posts email.received here.
    | webhook_secret: the signing secret of that Resend webhook (whsec_...).
    | api_key: a Resend key allowed to read received emails (RESEND_API_KEY by default).
    */
    'inbound_email' => [
        'domain' => env('INBOUND_EMAIL_DOMAIN', 'in.chevereia.com'),
        'webhook_secret' => env('RESEND_INBOUND_WEBHOOK_SECRET'),
        'api_key' => env('RESEND_INBOUND_API_KEY', env('RESEND_API_KEY')),
        'api_url' => env('RESEND_API_URL', 'https://api.resend.com'),
        'max_text_chars' => 12000,
        'text_retention_days' => 7,
    ],

    /*
    | Chévere IA Agents: receives forwarded emails as signed events.
    | Empty events_url: emails wait (encrypted, up to 7 days) until it is set.
    */
    'agents' => [
        'events_url' => env('AGENTS_EVENTS_URL'),
        'event_secret' => env('AGENTS_EVENT_SECRET'),
        'timeout' => (int) env('AGENTS_TIMEOUT', 10),
    ],

    'whatsapp' => [
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        // App secret from Meta (App settings → Basic). Signs every webhook POST.
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        // Graph API for sending. Verify the version Meta currently supports before changing it.
        'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v25.0'),
        'connect_timeout' => (int) env('WHATSAPP_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
