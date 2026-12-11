<?php

namespace App\Services\BotTele;

use Illuminate\Support\Facades\DB;

/** Keeps the text of group messages the bot sees. ponytail: never pruned, prune on created_at if the table gets too big. */
class ChatLog
{
    public function record(array $u): void
    {
        if (! in_array($u['chat_type'], ['group', 'supergroup'], true) || ($u['text'] === '' && ! $u['has_photo'])) {
            return;
        }

        DB::connection('bottele')->table('bot_chat_log')->insertOrIgnore([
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
    }
}
