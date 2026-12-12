<?php

namespace App\Services\BotTele;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Has the self-hosted vision model write down what a picture shows (screenshots, transfer slips), so chats with pictures can be searched and summarised. */
class ImageReader
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    private const PROMPT = 'Tulis isi gambar ini dalam bahasa Indonesia, singkat (paling banyak 5 kalimat). Salin persis semua teks, angka, nominal, nama, dan nomor yang terlihat. Jangan menebak apa yang tidak terlihat.';

    public function describe(string $bytes): string
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('Gambar bukan jpeg, png, atau webp, atau lebih dari 5 MB.');
        }

        $config = config('services.llm');
        if (blank($config['base_url'] ?? null) || blank($config['model'] ?? null)) {
            throw new RuntimeException('AI belum diatur.');
        }

        $response = Http::withToken((string) $config['api_key'])->acceptJson()->timeout(150)
            ->post(rtrim($config['base_url'], '/').'/chat/completions', [
                'model' => $config['model'],
                'stream' => false,
                'max_tokens' => 500,
                'messages' => [['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => self::PROMPT],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($bytes)]],
                ]]],
            ]);
        if ($response->failed()) {
            throw new RuntimeException('AI menjawab '.$response->status().' untuk gambar.');
        }

        // Some reasoning models put their thinking in the answer between <think> tags.
        $text = trim(preg_replace('#<think>.*?</think>#s', '', (string) $response->json('choices.0.message.content')));
        if ($text === '') {
            throw new RuntimeException('AI memberi deskripsi gambar kosong.');
        }

        return mb_substr(preg_replace('/\s+/', ' ', $text), 0, 1500);
    }
}
