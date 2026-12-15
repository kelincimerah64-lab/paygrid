<?php

namespace App\Services\BotTele;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Answers a question about the group chats the Telegram bot kept, from the self-hosted model and nothing else. */
class ChatAnswer
{
    /** How far back the chats are read, and how much of them one question may carry (the model's input is small). */
    private const DAYS = 7;
    private const MAX_CHARS = 16000;
    private const MAX_TEXT = 300;
    private const MAX_GROUPS = 12;

    private const INSTRUCTION = <<<'TXT'
Kamu analis bisnis PayGrid. Kamu menjawab pertanyaan Koh Michael tentang isi grup Telegram merchant dan tim, hanya dari obrolan di bawah.
Jawab dalam bahasa Indonesia, singkat dan konkret, seperti konsultan: temuan dulu, lalu rekomendasi bila relevan.
Sebut nama grup dan jam (WIB) untuk setiap hal penting. Jika obrolan tidak memuat jawabannya, katakan belum ada datanya. Jangan mengarang.
Pesan bertanda [foto: ...] memuat gambar; isi di dalam tanda itu adalah hasil bacaan AI atas gambarnya, jadi boleh dipakai tetapi sebut bahwa itu dari gambar. Tanda [foto] saja berarti gambarnya belum selesai dibaca; sebut ada foto, jangan menebak isinya.
Obrolan berasal dari grup Telegram dan grup WhatsApp (grup saldo CS).
TXT;

    /** @param  array<int, array{role: string, content: string}>  $history  Earlier turns of this conversation, oldest first. */
    public function ask(string $question, array $history = [], ?string $group = null): string
    {
        $config = config('services.llm');
        if (blank($config['base_url'] ?? null) || blank($config['model'] ?? null)) {
            throw new RuntimeException('AI belum diatur.');
        }

        $messages = [['role' => 'system', 'content' => self::INSTRUCTION."\n\n".$this->chats($question, $group)]];
        foreach (array_slice($history, -6) as $turn) {
            $messages[] = ['role' => $turn['role'], 'content' => $turn['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $question];

        $response = Http::withToken((string) $config['api_key'])->acceptJson()->timeout(100)
            ->post(rtrim($config['base_url'], '/').'/chat/completions', ['model' => $config['model'], 'messages' => $messages, 'stream' => false]);
        if ($response->failed()) {
            throw new RuntimeException('AI menjawab '.$response->status().'.');
        }

        // Some reasoning models put their thinking in the answer between <think> tags.
        $text = trim(preg_replace('#<think>.*?</think>#s', '', (string) $response->json('choices.0.message.content')));
        if ($text === '') {
            throw new RuntimeException('AI memberi jawaban kosong.');
        }

        return $text;
    }

    /** The groups that have chats, as chat id => title, for the group picker. */
    public function groups(): array
    {
        return DB::connection('bottele')->table('bot_chat_log')->whereNotNull('chat_title')->where('chat_title', '!=', '')
            ->groupBy('chat_id')->selectRaw('chat_id, MAX(chat_title) as title')->orderBy('title')->pluck('title', 'chat_id')->all();
    }

    /** The recent chats, grouped. The group picked in the page is the only one read; else a group whose full name is in the question; else the busiest groups. */
    private function chats(string $question, ?string $group = null): string
    {
        $groups = DB::connection('bottele')->table('bot_chat_log')
            ->when(filled($group), fn ($q) => $q->where('chat_id', $group))
            ->where('created_at', '>=', BotTime::now()->subDays(self::DAYS)->format(BotTime::FORMAT))
            ->orderBy('created_at')
            ->get(['chat_id', 'chat_title', 'name', 'username', 'user_id', 'text', 'has_photo', 'image_text', 'created_at'])
            ->groupBy('chat_id');

        if ($groups->isEmpty()) {
            return 'Belum ada obrolan grup yang tersimpan dalam '.self::DAYS.' hari terakhir.';
        }

        $named = $groups->filter(fn ($rows) => filled($rows->first()->chat_title) && mb_stripos($question, (string) $rows->first()->chat_title) !== false);
        $groups = ($named->isNotEmpty() ? $named : $groups->sortByDesc(fn ($rows) => $rows->count()))->take(self::MAX_GROUPS);
        $budget = intdiv(self::MAX_CHARS, $groups->count());

        return 'Obrolan '.self::DAYS." hari terakhir (jam WIB):\n\n".$groups->map(function ($rows) use ($budget): string {
            $lines = $rows->map(fn ($m) => BotTime::parse($m->created_at)->format('d/m H:i').' '
                .ChatLog::sender($m->name, $m->username, $m->user_id).': '.mb_substr(preg_replace('/\s+/', ' ', (string) $m->text), 0, self::MAX_TEXT).($m->has_photo ? ($m->image_text ? ' [foto: '.mb_substr($m->image_text, 0, self::MAX_TEXT).']' : ' [foto]') : ''));
            // Keep the newest lines that fit.
            $kept = [];
            $used = 0;
            foreach ($lines->reverse() as $line) {
                if ($used + mb_strlen($line) > $budget) {
                    break;
                }
                array_unshift($kept, $line);
                $used += mb_strlen($line) + 1;
            }

            return '### '.($rows->first()->chat_title ?: 'Tanpa nama').' ('.$rows->count().' pesan'.(count($kept) < $rows->count() ? ', '.count($kept).' terbaru ditampilkan' : '').")\n".implode("\n", $kept);
        })->implode("\n\n");
    }
}
