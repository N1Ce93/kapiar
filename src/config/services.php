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

    'site_access' => [
        'password_hash' => env('SITE_ACCESS_PASSWORD_HASH'),
    ],

    'telegram' => [
        'monitoring_enabled' => env('TELEGRAM_MONITORING_ENABLED', false),
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
        'review_thread_id' => env('TELEGRAM_REVIEW_THREAD_ID'),
        'reply_to_chat_id' => env('TELEGRAM_REPLY_TO_CHAT_ID'),
        'reply_to_message_id' => env('TELEGRAM_REPLY_TO_MESSAGE_ID'),
        'api_id' => env('TELEGRAM_API_ID'),
        'api_hash' => env('TELEGRAM_API_HASH'),
        'session' => env('TELEGRAM_SESSION', storage_path('app/telegram/client.session')),
    ],

    'instagram' => [
        'monitoring_enabled' => env('INSTAGRAM_MONITORING_ENABLED', false),
        'client_id' => env('INSTAGRAM_CLIENT_ID'),
        'client_secret' => env('INSTAGRAM_CLIENT_SECRET'),
        'redirect_uri' => env('INSTAGRAM_REDIRECT_URI'),
        'user_id' => env('INSTAGRAM_USER_ID'),
        'graph_version' => env('INSTAGRAM_GRAPH_VERSION', 'v25.0'),
        'scopes' => env('INSTAGRAM_SCOPES', 'instagram_basic,instagram_manage_insights,pages_read_engagement,pages_show_list,business_management'),
        'requests_per_hour' => env('INSTAGRAM_REQUESTS_PER_HOUR', 180),
    ],

    'gmail' => [
        'monitoring_enabled' => env('GMAIL_MONITORING_ENABLED', false),
        'client_id' => env('GMAIL_CLIENT_ID'),
        'client_secret' => env('GMAIL_CLIENT_SECRET'),
        'refresh_token' => env('GMAIL_REFRESH_TOKEN'),
        'quota_units_per_minute' => env('GMAIL_QUOTA_UNITS_PER_MINUTE', 4000),
        'max_retries' => env('GMAIL_MAX_RETRIES', 3),
        'max_retry_delay_seconds' => env('GMAIL_MAX_RETRY_DELAY_SECONDS', 120),
    ],

];
