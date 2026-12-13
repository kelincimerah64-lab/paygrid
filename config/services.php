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

    'ops_assistant' => [
        'token' => env('OPS_ASSISTANT_TOKEN'),
    ],

    // Co PayGrid (the WhatsApp ops bot) posts the balance reports it reads in the group with this token.
    'saldo_reports' => [
        'token' => env('SALDO_REPORT_TOKEN'),
    ],

    // The self-hosted OpenAI-compatible model (Ollama) that answers on the User Summary page.
    'llm' => [
        'base_url' => env('LLM_BASE_URL'),
        'api_key' => env('LLM_API_KEY'),
        'model' => env('LLM_MODEL'),
    ],

    // WAHA's message events for Co PayGrid arrive here, signed with this key, and are passed on to Co PayGrid's own port.
    'co_webhook' => [
        'hmac_key' => env('CO_WEBHOOK_HMAC_KEY'),
        'forward_to' => env('CO_WEBHOOK_FORWARD_TO', 'http://127.0.0.1:8787/webhook'),
        // The group whose messages are kept in storage/logs/waha-group-*.log (PayGrid Automation).
        'keep_chat' => env('CO_WEBHOOK_KEEP_CHAT', '120363428088499482@g.us'),
        // The WhatsApp groups whose messages go into the chat log for the summaries: "id=Name;id=Name" (the three balance groups).
        'record_chats' => env('CO_WEBHOOK_RECORD_CHATS', '120363429687100596@g.us=S1 CS INA Pagi;120363414295006790@g.us=S2 CS INA SIANG SORE;120363429223548092@g.us=S3 CS INA 23:07'),
        // WAHA of the Co PayGrid number, to fetch the pictures of those messages.
        'waha_url' => env('CO_WEBHOOK_WAHA_URL'),
        'waha_key' => env('CO_WEBHOOK_WAHA_KEY'),
        'waha_session' => env('CO_WEBHOOK_WAHA_SESSION', 'co-paygrid'),
    ],

    // MA usernames (comma separated) that may also open the User Summary page. Empty: none.
    'user_summary' => [
        'ma_usernames' => env('USER_SUMMARY_MA_USERNAMES'),
    ],

    // Someone tagged in a Telegram group gets a WhatsApp message about it: the Telegram username (without @) and the WhatsApp number (digits). Off until both are set.
    'mention_notice' => [
        'username' => env('MENTION_NOTICE_USERNAME'),
        'wa' => env('MENTION_NOTICE_WA'),
    ],

    'telegram_bot' => [
        'callback_token' => env('TELEGRAM_BOT_CALLBACK_TOKEN'),
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
    ],

];
