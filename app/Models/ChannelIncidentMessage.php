<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelIncidentMessage extends Model
{
    protected $fillable = [
        'channel_incident_id', 'source_chat_log_id', 'channel', 'chat_title', 'snippet', 'occurred_at',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
    ];

    public function incident(): BelongsTo
    {
        return $this->belongsTo(ChannelIncident::class, 'channel_incident_id');
    }
}
