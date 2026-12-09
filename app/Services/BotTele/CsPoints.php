<?php

namespace App\Services\BotTele;

use App\Models\BotTelegramContact;
use Illuminate\Support\Facades\DB;

/**
 * CS incentive points: a reaction from someone outside the CS team on a CS message is one point.
 * The CS team is the "cs" list on the CS Pusat page "Daftar Bot Telegram", plus BOTTELE_CS_USER_IDS.
 */
class CsPoints
{
    public static function isCs(mixed $userId): bool
    {
        return in_array((string) $userId, BotTelegramContact::csUserIds(), true);
    }

    /** ponytail: bot_cs_messages is never pruned; prune on created_at if the table ever gets too big. */
    public function recordMessage(array $u): void
    {
        if (! in_array($u['chat_type'], ['group', 'supergroup'], true) || ! self::isCs($u['user_id'])) {
            return;
        }

        DB::connection('bottele')->table('bot_cs_messages')->insertOrIgnore([
            'chat_id' => $u['chat_id'],
            'message_id' => $u['message_id'],
            'cs_user_id' => $u['user_id'],
            'cs_name' => trim($u['first_name'].' '.$u['last_name']) ?: ($u['username'] ?: (string) $u['user_id']),
            'created_at' => BotTime::nowString(),
        ]);
    }

    public function recordReaction(array $reaction): void
    {
        // Anonymous admins have no user, so their reaction cannot be checked against the CS team.
        $user = $reaction['user'] ?? null;
        if (! is_array($user) || ! empty($user['is_bot'])) {
            return;
        }

        $db = DB::connection('bottele');
        $key = ['chat_id' => $reaction['chat']['id'], 'message_id' => $reaction['message_id']];

        if (empty($reaction['new_reaction'])) {
            $db->table('bot_cs_points')->where($key + ['reactor_user_id' => $user['id']])->delete();

            return;
        }

        $csUserId = $db->table('bot_cs_messages')->where($key)->value('cs_user_id');
        if ($csUserId === null || self::isCs($user['id'])) {
            return;
        }

        $db->table('bot_cs_points')->insertOrIgnore($key + [
            'reactor_user_id' => $user['id'],
            'cs_user_id' => $csUserId,
            'created_at' => BotTime::nowString(),
        ]);
    }
}
