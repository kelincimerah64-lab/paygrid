<?php

namespace App\Jobs;

use App\Services\BotTele\ImageReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Fetches the picture of a kept group message, has the AI describe it, and keeps the description next to the message. */
class DescribeChatImage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // The assistant queue's worker allows 180 seconds; the default one only 60, too short for a vision model.
    public int $timeout = 170;

    // The self-hosted model sometimes drops a request (empty reply, connection reset); a later try usually gets through.
    public int $tries = 3;

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 180];
    }

    /** @param  string  $source  'telegram' (ref is a file id) or 'wa' (ref is the media address WAHA gave) */
    public function __construct(public string $chatId, public string $messageId, public string $source, public string $ref)
    {
        $this->onConnection('redis-assistant')->onQueue('assistant');
    }

    public function handle(ImageReader $reader): void
    {
        $description = $reader->describe($this->source === 'telegram' ? $this->telegramBytes() : $this->waBytes());

        DB::connection('bottele')->table('bot_chat_log')
            ->where('chat_id', $this->chatId)->where('message_id', $this->messageId)
            ->update(['image_text' => $description]);
    }

    /** The bot token is part of the address, so a failure never carries the address along. */
    private function telegramBytes(): string
    {
        // The token of the bot that sits in the groups (the same one TelegramClient uses).
        $token = (string) config('bottele.bot_token');
        try {
            $file = Http::timeout(20)->get("https://api.telegram.org/bot{$token}/getFile", ['file_id' => $this->ref]);
            $path = $file->successful() ? $file->json('result.file_path') : null;
            $bytes = $path ? Http::timeout(30)->get("https://api.telegram.org/file/bot{$token}/{$path}") : null;
        } catch (ConnectionException) {
            throw new RuntimeException('Telegram tidak bisa dihubungi untuk mengambil gambar.');
        }
        if (! $bytes || $bytes->failed()) {
            throw new RuntimeException('Telegram tidak memberi gambarnya.');
        }

        return $bytes->body();
    }

    /** WAHA writes its own internal address (localhost:3000) into the media address, so only its path is used, on the configured host. */
    private function waBytes(): string
    {
        $base = rtrim((string) config('services.co_webhook.waha_url'), '/');
        $key = (string) config('services.co_webhook.waha_key');
        if ($base === '' || $key === '') {
            throw new RuntimeException('Alamat atau kunci WAHA untuk Co PayGrid belum diatur.');
        }

        $parts = parse_url($this->ref);
        $response = Http::withHeaders(['X-Api-Key' => $key])->timeout(30)->get($base.($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : ''));
        if ($response->failed()) {
            throw new RuntimeException('WAHA tidak memberi gambarnya ('.$response->status().').');
        }

        return $response->body();
    }
}
