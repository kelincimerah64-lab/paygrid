<?php

namespace App\Console\Commands;

use App\Services\ChannelIncidentScanner;
use Illuminate\Console\Command;

class ScanChannelIncidentsCommand extends Command
{
    protected $signature = 'channel-incidents:scan';

    protected $description = 'Read new bot_chat_log rows, correlate with open channel incidents via one LLM call, and upsert channel_incidents/channel_incident_messages.';

    public function handle(ChannelIncidentScanner $scanner): int
    {
        $scanner->scan();

        return self::SUCCESS;
    }
}
