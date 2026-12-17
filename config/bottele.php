<?php

// Telegram support bot ported from the n8n "Merchant Support Bot" workflow
// and its scheduled/WAHA companion workflows. See docs/bot-tele.md.
return [
    'bot_token' => env('BOTTELE_TELEGRAM_BOT_TOKEN'),

    // Must match the secret_token passed to setWebhook; requests without it are rejected.
    'webhook_secret' => env('BOTTELE_TELEGRAM_WEBHOOK_SECRET'),

    // n8n used one group (-1004445566939) for both /checkticket and the tech ticket feed.
    'admin_chat_id' => env('BOTTELE_ADMIN_CHAT_ID'),
    'tech_chat_id' => env('BOTTELE_TECH_CHAT_ID'),
    'ip_approval_chat_id' => env('BOTTELE_IP_APPROVAL_CHAT_ID'),

    // Private chat of the PIC who gets auto-assign escalations (n8n hardcoded one person's id).
    'pic_escalation_chat_id' => env('BOTTELE_PIC_ESCALATION_CHAT_ID'),

    // Tech Support leader, tagged on every open-ticket reminder.
    'leader_user_id' => env('BOTTELE_LEADER_USER_ID'),
    'leader_name' => env('BOTTELE_LEADER_NAME', 'Leader'),

    // Every bot timestamp is stored as Asia/Jakarta wall-clock time, like the Google Sheet it replaces.
    'timezone' => 'Asia/Jakarta',

    'attendance_hours' => 8,

    // Optional Jakarta time: the scheduled ticket jobs ignore tickets created before it.
    // Leave empty in production to keep handling every OPEN ticket, as n8n did.
    'automation_since' => env('BOTTELE_AUTOMATION_SINCE'),

    // Private chat (a user id) that bottele:health-check reports problems to every hour; empty = off.
    'health_report_chat_id' => env('BOTTELE_HEALTH_REPORT_CHAT_ID'),

    // Comma-separated groups where a chat containing an IP or a PIC's email becomes a request; empty = off.
    'request_chat_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('BOTTELE_REQUEST_CHAT_IDS'))))),

    // Comma-separated user ids told when a Reset Password ticket is resolved, to send the password by hand; empty = off.
    // Each person must have sent /start to the bot, or Telegram refuses the private message.
    'password_sender_chat_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('BOTTELE_PASSWORD_SENDER_CHAT_IDS'))))),

    // Comma-separated Telegram user ids of the CS team, who earn reaction points; empty = no one does.
    'cs_user_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('BOTTELE_CS_USER_IDS'))))),

    // Comma-separated Telegram user ids and usernames (no @) of our own people besides the CS and Tech Support
    // team on their page, e.g. the bosses; the daily summary tells them apart from the merchants.
    'team_user_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('BOTTELE_TEAM_USER_IDS'))))),
    'team_usernames' => array_values(array_filter(array_map('trim', explode(',', (string) env('BOTTELE_TEAM_USERNAMES'))))),

    // Comma-separated user ids (the CS Lead and the Tech Lead) that get the report at the end of every CS shift; empty = off.
    'shift_report_chat_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('BOTTELE_SHIFT_REPORT_CHAT_IDS'))))),

    // Start time (WIB) of CS shift 1, 2 and 3; each shift ends where the next one starts.
    'cs_shift_starts' => array_map('trim', explode(',', (string) env('BOTTELE_CS_SHIFT_STARTS', '08:00,15:00,23:00'))),
    // How many people each shift needs (Koh Michael: 6, 8, 6); the "CS & Tech Support" page counts coverage against it.
    'cs_shift_targets' => array_map('intval', explode(',', (string) env('BOTTELE_CS_SHIFT_TARGETS', '6,8,6'))),
    // A CS who checks in this many minutes early counts for the shift about to start.
    'cs_shift_early_minutes' => (int) env('BOTTELE_CS_SHIFT_EARLY_MINUTES', 60),

    // Comma-separated user ids that get the weekly CS points recap; empty = off.
    'cs_points_report_chat_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('BOTTELE_CS_POINTS_REPORT_CHAT_IDS'))))),

    // WhatsApp (WAHA) approval poll for IP Whitelist tickets created on the PayGrid web.
    // Defaults reuse the WAHA server PayGrid already talks to for WA tickets.
    'waha' => [
        // `?:` rather than env()'s default, because a present-but-blank BOTTELE_WAHA_* line must still fall back.
        'base_url' => env('BOTTELE_WAHA_BASE_URL') ?: env('PAYGRID_WHATSAPP_API_URL'),
        'api_key' => env('BOTTELE_WAHA_API_KEY') ?: env('PAYGRID_WHATSAPP_API_KEY'),
        'session' => env('BOTTELE_WAHA_SESSION') ?: env('PAYGRID_WHATSAPP_SESSION') ?: 'default',
        'ip_approval_group_id' => env('BOTTELE_WAHA_IP_APPROVAL_GROUP_ID'),
        // HMAC key configured on the WAHA webhook; incoming events without a valid signature are rejected.
        'webhook_hmac_key' => env('BOTTELE_WAHA_WEBHOOK_HMAC_KEY'),
    ],
];
