<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChannelIncident extends Model
{
    protected $fillable = [
        'title', 'urgency', 'urgency_rank', 'status', 'channels_seen', 'first_seen_at', 'last_seen_at',
    ];

    protected $casts = [
        'channels_seen' => 'array',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(ChannelIncidentMessage::class);
    }
}
