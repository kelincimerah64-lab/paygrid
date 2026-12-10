<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Everyone the support bot needs to know, managed by CS Pusat on the "Daftar Bot Telegram" page:
 * - pic:    approved list; may request WL IP / Create User / Reset Password (by user id or @username)
 * - cs:     moved to BotPersonnel (page "CS & Tech Support"); old rows are copied there by a migration
 * - notify: gets the "send the password by hand" push and the weekly points recap (must /start the bot)
 * - group:  merchant group; the bot reads requests there and names the merchant on its tickets
 * The BOTTELE_* .env lists still work and are added to these.
 */
class BotTelegramContact extends Model
{
    public const ROLES = ['pic', 'notify', 'group'];

    protected $connection = 'bottele';

    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return Collection<int, string> merchant names; a sender can stand for several */
    public static function merchantsFor(mixed $userId, mixed $username, mixed $chatId): Collection
    {
        return static::query()
            ->where('role', 'pic')
            ->where(function ($q) use ($userId, $username) {
                $q->where('telegram_user_id', $userId);
                if ((string) $username !== '') {
                    $q->orWhere('telegram_username', $username);
                }
            })
            ->where(fn ($q) => $q->whereNull('chat_id')->orWhere('chat_id', $chatId))
            ->pluck('merchant_name')
            ->unique()
            ->values();
    }

    /**
     * The merchant a whole group belongs to. It names the merchant on a ticket but never makes the
     * sender a PIC, so it cannot let a stranger's request through.
     *
     * @return Collection<int, string>
     */
    public static function merchantsOfGroup(mixed $chatId): Collection
    {
        return static::query()->where('role', 'group')->where('chat_id', $chatId)->pluck('merchant_name')->unique()->values();
    }

    /** Anyone on the lists (PIC by id or @username, CS and notification recipients by id) may open /support in a registered group. */
    public static function isRegistered(mixed $userId, mixed $username): bool
    {
        return static::query()
            ->whereIn('role', ['pic', 'notify'])
            ->where(function ($q) use ($userId, $username) {
                $q->where('telegram_user_id', $userId);
                if ((string) $username !== '') {
                    $q->orWhere('telegram_username', $username);
                }
            })
            ->exists()
            // The CS and Tech Support team are on their own page now.
            || BotPersonnel::query()->active()->where('telegram_user_id', (string) $userId)->exists();
    }

    /** @return list<string> */
    public static function csUserIds(): array
    {
        return self::merged('bottele.cs_user_ids', BotPersonnel::query()->active()->where('department', 'cs')->whereNotNull('telegram_user_id')->pluck('telegram_user_id'));
    }

    /** @return list<string> recipients of one push list ($configKey) plus everyone registered as notify */
    public static function notifyChatIds(string $configKey): array
    {
        return self::merged($configKey, static::query()->where('role', 'notify')->pluck('telegram_user_id'));
    }

    /** @return list<string> */
    public static function requestChatIds(): array
    {
        return self::merged('bottele.request_chat_ids', static::query()->where('role', 'group')->pluck('chat_id'));
    }

    /** @return list<string> */
    private static function merged(string $configKey, Collection $fromDb): array
    {
        return collect((array) config($configKey))->merge($fromDb)->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
    }
}
