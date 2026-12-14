<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Read-only mirror of bottele.bot_chat_log (Telegram + allowlisted WhatsApp
 * group chat history, written by BotTele's own ChatLog service). Never
 * create/update/delete through this model - the bottele connection is owned
 * by BotTele, this app only reads it.
 */
class BotChatLog extends Model
{
    protected $connection = 'bottele';

    protected $table = 'bot_chat_log';

    public $timestamps = false;

    protected $guarded = ['id'];

    public function channel(): string
    {
        return str_contains((string) $this->chat_id, '@') ? 'whatsapp' : 'telegram';
    }
}
