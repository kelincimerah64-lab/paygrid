<?php

namespace App\Services\BotTele;

use App\Jobs\DescribeChatImage;
use Illuminate\Support\Facades\DB;

/** Keeps the text of group messages the bot sees (Telegram) or hears about from WAHA (WhatsApp). ponytail: never pruned, prune on created_at if the table gets too big. */
class ChatLog
{
    public function record(array $u): void
    {
        if (! in_array($u['chat_type'], ['group', 'supergroup'], true) || ($u['text'] === '' && ! $u['has_photo'])) {
            return;
        }

        $kept = DB::connection('bottele')->table('bot_chat_log')->insertOrIgnore([
            'chat_id' => $u['chat_id'],
            'chat_title' => $u['chat_title'] ?: null,
            'message_id' => $u['message_id'],
            'user_id' => $u['user_id'] ?: null,
            'name' => trim($u['first_name'].' '.$u['last_name']) ?: ($u['author_signature'] ?? '') ?: null,
            'username' => $u['username'] ?: null,
            'text' => $u['text'] !== '' ? $u['text'] : null,
            'has_photo' => $u['has_photo'],
            'photo_file_id' => $u['photo_file_id'] ?: null,
            'created_at' => BotTime::nowString(),
        ]);

        if ($kept && $u['has_photo'] && $u['photo_file_id']) {
            DescribeChatImage::dispatch((string) $u['chat_id'], (string) $u['message_id'], 'telegram', (string) $u['photo_file_id']);
        }
    }

    /** One message of a WhatsApp group. `$imageUrl` is WAHA's address of its picture, when it has one. */
    public function recordWhatsApp(string $chatId, string $title, string $messageId, ?string $name, string $text, ?string $imageUrl): void
    {
        if ($text === '' && ! $imageUrl) {
            return;
        }

        $kept = DB::connection('bottele')->table('bot_chat_log')->insertOrIgnore([
            'chat_id' => $chatId,
            'chat_title' => $title,
            'message_id' => $messageId,
            'name' => $name ?: null,
            'text' => $text !== '' ? $text : null,
            'has_photo' => (bool) $imageUrl,
            'photo_file_id' => null,
            'created_at' => BotTime::nowString(),
        ]);

        if ($kept && $imageUrl) {
            DescribeChatImage::dispatch($chatId, $messageId, 'wa', $imageUrl);
        }
    }
}
