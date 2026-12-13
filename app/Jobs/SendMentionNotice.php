<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Tells the tagged person on WhatsApp (through the Co PayGrid number) that they were tagged in a Telegram group. */
class SendMentionNotice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public string $wa, public string $text)
    {
    }

    public function handle(): void
    {
        $base = rtrim((string) config('services.co_webhook.waha_url'), '/');
        $key = (string) config('services.co_webhook.waha_key');
        if ($base === '' || $key === '') {
            throw new RuntimeException('Alamat atau kunci WAHA belum diatur.');
        }

        $response = Http::withHeaders(['X-Api-Key' => $key])->timeout(20)->post($base.'/api/sendText', [
            'session' => config('services.co_webhook.waha_session'),
            'chatId' => $this->wa.'@c.us',
            'text' => $this->text,
        ]);
        if ($response->failed()) {
            throw new RuntimeException('WAHA menjawab '.$response->status().'.');
        }
    }
}
