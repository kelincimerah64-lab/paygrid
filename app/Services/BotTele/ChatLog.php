<?php

namespace App\Services\BotTele;

use App\Jobs\DescribeChatImage;
use App\Jobs\SendMentionNotice;
use App\Models\BotPersonnel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Keeps the text of group messages the bot sees (Telegram) or hears about from WAHA (WhatsApp). ponytail: never pruned, prune on created_at if the table gets too big. */
class ChatLog
{
    /** Who sent it. A profile named "Unknown" says nothing, so the @username and the Telegram id are shown with it. */
    public static function sender(?string $name, ?string $username, mixed $userId = null): string
    {
        $name = trim((string) $name);
        if ($name !== '' && strtolower(preg_replace('/\s+/', '', $name)) !== 'unknown') {
            return $name;
        }

        $username = trim((string) $username);
        $ids = array_filter([$username !== '' ? '@'.$username : '', (string) $userId !== '' ? 'id '.$userId : '']);
        if ($ids === []) {
            return $name ?: 'Tanpa nama';
        }

        return $name === '' ? implode(', ', $ids) : $name.' ('.implode(', ', $ids).')';
    }

    /**
     * Who counts as our own people: the active CS and Tech Support team on their page plus BOTTELE_TEAM_USER_IDS / BOTTELE_TEAM_USERNAMES.
     *
     * @return array{ids: array<string, true>, usernames: array<string, true>}
     */
    public static function team(): array
    {
        $people = BotPersonnel::query()->active()->get(['telegram_user_id', 'telegram_username']);
        $ids = $people->pluck('telegram_user_id')->merge((array) config('bottele.team_user_ids'));
        $usernames = $people->pluck('telegram_username')->merge((array) config('bottele.team_usernames'));

        return [
            'ids' => $ids->filter()->mapWithKeys(fn ($id) => [(string) $id => true])->all(),
            'usernames' => $usernames->filter()->mapWithKeys(fn ($u) => [strtolower(ltrim((string) $u, '@')) => true])->all(),
        ];
    }

    /** @param array{ids: array<string, true>, usernames: array<string, true>} $team from team() */
    public static function isTeam(array $team, mixed $userId, ?string $username): bool
    {
        return isset($team['ids'][(string) $userId]) || ((string) $username !== '' && isset($team['usernames'][strtolower($username)]));
    }

    /** t.me link of a message in a supergroup (chat id -100…); null for any other chat, which has none. */
    public static function messageLink(mixed $chatId, mixed $messageId): ?string
    {
        return preg_match('/^-100(\d+)$/', (string) $chatId, $m) && (string) $messageId !== '' ? 'https://t.me/c/'.$m[1].'/'.$messageId : null;
    }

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

        if ($kept) {
            $this->noticeMention($u);
        }
    }

    /** The bot was put in a group (Telegram's my_chat_member): one line in the log, so the group is listed before anyone writes in it. */
    public function recordBotAdded(array $member): void
    {
        $chat = (array) ($member['chat'] ?? []);
        $joined = in_array($member['new_chat_member']['status'] ?? '', ['member', 'administrator'], true)
            && ! in_array($member['old_chat_member']['status'] ?? '', ['member', 'administrator'], true);
        if (! in_array($chat['type'] ?? '', ['group', 'supergroup'], true) || ! $joined) {
            return;
        }

        $by = (array) ($member['from'] ?? []);
        $name = trim(($by['first_name'] ?? '').' '.($by['last_name'] ?? '')) ?: ($by['username'] ?? 'seseorang');
        DB::connection('bottele')->table('bot_chat_log')->insertOrIgnore([
            'chat_id' => $chat['id'],
            'chat_title' => ($chat['title'] ?? '') ?: null,
            'message_id' => 'bot-added-'.($member['date'] ?? time()),
            'user_id' => $by['id'] ?? null,
            'name' => 'Sistem',
            'text' => "Bot ditambahkan ke grup oleh {$name}",
            'has_photo' => 0,
            'created_at' => BotTime::nowString(),
        ]);
    }

    /** A message that tags the configured person goes to their WhatsApp, at most one per group every two minutes. */
    private function noticeMention(array $u): void
    {
        $username = ltrim((string) config('services.mention_notice.username'), '@');
        $wa = preg_replace('/\D/', '', (string) config('services.mention_notice.wa'));
        if ($username === '' || $wa === '' || ! preg_match('/(?<![\w])@'.preg_quote($username, '/').'(?![\w])/iu', (string) $u['text'])) {
            return;
        }
        // Their own messages never notify them.
        if (strcasecmp((string) $u['username'], $username) === 0 || ! Cache::add('mention-notice:'.$u['chat_id'], 1, 120)) {
            return;
        }

        $name = self::sender(trim($u['first_name'].' '.$u['last_name']), $u['username'], $u['user_id']);
        $link = self::messageLink($u['chat_id'], $u['message_id']);
        SendMentionNotice::dispatch($wa, "Kamu di-tag di grup Telegram *".($u['chat_title'] ?: 'Tanpa nama')."*\nDari: {$name}\nTelegram ID: ".($u['user_id'] ?: '-').($link ? "\nLink: {$link}" : '')."\n\n".mb_substr(preg_replace('/\s+/', ' ', (string) $u['text']), 0, 300));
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
