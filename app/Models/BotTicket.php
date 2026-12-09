<?php

namespace App\Models;

use App\Services\BotTele\BotTime;
use Illuminate\Database\Eloquent\Model;

/**
 * Telegram support bot ticket (former "Tickets" sheet). Looked up by the
 * business key ticket_id, never by id. Timestamps are Asia/Jakarta wall-clock
 * strings set by the bot itself, so Eloquent timestamps are off.
 */
class BotTicket extends Model
{
    protected $connection = 'bottele';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'has_attachment' => 'boolean',
        'escalated' => 'boolean',
    ];

    public function getRouteKeyName(): string
    {
        return 'ticket_id';
    }

    public static function findByTicketId(string $ticketId): ?self
    {
        return static::query()->where('ticket_id', $ticketId)->first();
    }

    /**
     * HGT-{ymd Jakarta}-{4 random digits}, 10 digits in all so people can read it out (n8n used 27).
     * ponytail: a free number is looked up first; two tickets racing to the same number in the same
     * instant would hit the unique index. Switch to a per-day sequence row if volume ever makes that real.
     */
    public static function newTicketId(): string
    {
        do {
            $id = 'HGT-'.BotTime::now()->format('ymd').'-'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (static::query()->where('ticket_id', $id)->exists());

        return $id;
    }
}
