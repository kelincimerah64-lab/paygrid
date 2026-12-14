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

    'n8n' => [
        'ip_whitelist_webhook_url' => env('N8N_IP_WHITELIST_WEBHOOK_URL'),
        'callback_token' => env('N8N_CALLBACK_TOKEN'),
    ],

    // Co PayGrid and Data PayGrid (tools/co-paygrid): the dashboard reads their WhatsApp QR codes from here.
    'co_paygrid' => [
        'url' => env('CO_PAYGRID_STATUS_URL', 'http://127.0.0.1:8787'),
        'token' => env('CO_PAYGRID_STATUS_TOKEN'),
    ],

    'ops_assistant' => [
        'token' => env('OPS_ASSISTANT_TOKEN'),
    ],

    'telegram_bot' => [
        'callback_token' => env('TELEGRAM_BOT_CALLBACK_TOKEN'),
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
    ],

    // Access gate for the Correlated Incident Feed (/channel-incidents), in
    // addition to role superadmin/user_summary - see ChannelIncidentController.
    'channel_incidents' => [
        'allowed_usernames' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CHANNEL_INCIDENTS_ALLOWED_USERNAMES', ''))
        ))),
    ],

];
