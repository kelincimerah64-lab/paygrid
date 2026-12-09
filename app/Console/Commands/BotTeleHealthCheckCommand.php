<?php

namespace App\Console\Commands;

use App\Models\BotTicket;
use App\Services\BotTele\BotTime;
use App\Services\BotTele\TelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Hourly look back over the last hour of the support bot. When something went wrong
 * (tickets expired or escalated, tickets left waiting, old tickets processed, bot errors
 * in the log) it sends one report to BOTTELE_HEALTH_REPORT_CHAT_ID; otherwise it stays quiet.
 */
class BotTeleHealthCheckCommand extends Command
{
    protected $signature = 'bottele:health-check';

    protected $description = 'Report support bot problems of the last hour to the health report chat.';

    private const MAX_IDS = 5;

    // How far back into laravel.log to read; an hour of logs fits well inside this.
    private const LOG_TAIL_BYTES = 5_000_000;

    public function handle(TelegramClient $telegram): int
    {
        $chatId = (string) config('bottele.health_report_chat_id');
        if ((string) config('bottele.bot_token') === '' || $chatId === '') {
            return self::SUCCESS;
        }

        $now = BotTime::now();
        $findings = $this->findings($now);
        if ($findings === []) {
            return self::SUCCESS;
        }

        $header = '🐞 <b>BOT TELE HEALTH CHECK</b>'."\n".$now->subHour()->format('d/m H:i').' – '.$now->format('H:i').' WIB';
        $telegram->sendMessage($chatId, $header."\n\n".implode("\n\n", $findings));
        $this->info(count($findings).' finding(s) reported.');

        return self::SUCCESS;
    }

    /** @return list<string> one HTML paragraph per problem found */
    private function findings(CarbonImmutable $now): array
    {
        $since = $now->subHour()->format(BotTime::FORMAT);
        $findings = [];

        $expired = BotTicket::query()->where('status', 'EXPIRED')->where('completed_at', '>=', $since)->pluck('ticket_id');
        if ($expired->isNotEmpty()) {
            $findings[] = '🔴 <b>'.$expired->count().' tiket EXPIRED</b> tanpa ditangani'."\n".$this->ids($expired);
        }

        $escalated = BotTicket::query()->where('escalated', true)->where('escalated_at', '>=', $since)->get(['ticket_id', 'assigned_name']);
        if ($escalated->isNotEmpty()) {
            $names = $escalated->pluck('assigned_name')->filter()->unique()->implode(', ');
            $findings[] = '🟠 <b>'.$escalated->count().' tiket di-escalate</b> ke PIC (tidak di-Start 10 menit oleh: '.e($names ?: '-').')'."\n".$this->ids($escalated->pluck('ticket_id'));
        }

        // Crossed the one-hour mark during this hour, so each waiting ticket is reported once.
        $waiting = BotTicket::query()->where('status', 'OPEN')->whereNull('assigned_user_id')
            ->where('created_at', '>=', $now->subHours(2)->format(BotTime::FORMAT))
            ->where('created_at', '<', $since)
            ->pluck('ticket_id');
        if ($waiting->isNotEmpty()) {
            $findings[] = '⏳ <b>'.$waiting->count().' tiket OPEN lebih dari 1 jam</b> belum diambil (cek apakah ada teknisi yang absen)'."\n".$this->ids($waiting);
        }

        $automationSince = BotTime::parse(config('bottele.automation_since'));
        if ($automationSince) {
            $old = BotTicket::query()->where('created_at', '<', $automationSince->format(BotTime::FORMAT))->where('updated_at', '>=', $since)->pluck('ticket_id');
            if ($old->isNotEmpty()) {
                $findings[] = '⚠️ <b>'.$old->count().' tiket lama ikut diproses</b> (dibuat sebelum BOTTELE_AUTOMATION_SINCE; restart paygrid-scheduler?)'."\n".$this->ids($old);
            }
        }

        $errors = $this->logErrors($now->subHour());
        if ($errors !== []) {
            arsort($errors);
            $lines = array_map(fn (string $what, int $n): string => '• '.e($what).' ×'.$n."\n  ↳ Dugaan: ".e($this->guess($what)), array_keys($errors), $errors);
            $findings[] = '🧯 <b>'.array_sum($errors).' error bot di log</b>'."\n".implode("\n", array_slice($lines, 0, self::MAX_IDS));
        }

        return $findings;
    }

    /**
     * Bot warnings and errors in laravel.log since $since, counted per kind.
     * A failed answerCallbackQuery is left out: a late answer only means the spinner already stopped.
     *
     * @return array<string, int>
     */
    private function logErrors(CarbonImmutable $since): array
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path)) {
            return [];
        }

        $handle = fopen($path, 'rb');
        fseek($handle, max(0, filesize($path) - self::LOG_TAIL_BYTES));
        $tail = stream_get_contents($handle);
        fclose($handle);

        // Log lines are stamped in the app timezone, not the bot's Jakarta time.
        $sinceStamp = $since->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $counts = [];
        // One entry per log record: Telegram's error description sits on the line after the header.
        foreach (preg_split('/\n(?=\[\d{4}-)/', $tail) as $entry) {
            if (! preg_match('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\] \w+\.(WARNING|ERROR|CRITICAL): (.*)$/s', $entry, $m) || $m[1] < $sinceStamp) {
                continue;
            }
            if (str_starts_with($m[3], 'bottele.')) {
                if (str_contains($m[3], '"method":"answerCallbackQuery"')) {
                    continue;
                }
                $what = strtok($m[3], ' ').(preg_match('/"method":"(\w+)"/', $m[3], $method) ? ' '.$method[1] : '')
                    .(preg_match('/description\W+([^"\\\\]+)/', $m[3], $reason) ? ' — '.$reason[1] : '');
            } elseif ($m[2] !== 'WARNING' && str_contains($m[3], 'BotTele')) {
                $what = mb_strimwidth(strtok($m[3], "\n"), 0, 120, '…');
            } else {
                continue;
            }
            $counts[$what] = ($counts[$what] ?? 0) + 1;
        }

        return $counts;
    }

    /** A likely cause for a logged error, from Telegram's reason where there is one. */
    private function guess(string $what): string
    {
        foreach ([
            'chat not found' => 'bot belum ada di grup/chat itu, ID grup berubah (grup di-upgrade jadi supergroup), atau penerima belum /start ke bot',
            "can't initiate conversation" => 'penerima belum pernah /start ke bot',
            'bot was blocked' => 'penerima memblokir bot',
            'bot was kicked' => 'bot dikeluarkan dari grup',
            'not a member' => 'bot bukan anggota grup itu',
            'not enough rights' => 'bot bukan admin atau haknya kurang di grup itu',
            'upgraded to a supergroup' => 'grup di-upgrade jadi supergroup; ganti ID lama ke ID baru (-100...)',
            'message is not modified' => 'isi pesan sama dengan sebelumnya; aman diabaikan',
            'message to edit not found' => 'pesan yang mau diubah sudah dihapus; biasanya aman diabaikan',
            'message to delete not found' => 'pesan sudah dihapus lebih dulu; aman diabaikan',
            "message can't be deleted" => 'pesan lebih dari 48 jam, atau bot bukan admin',
            'Too Many Requests' => 'terkena batas kirim Telegram karena terlalu banyak pesan sekaligus',
            'Unauthorized' => 'token bot salah atau sudah dicabut',
            'telegram_not_configured' => 'BOTTELE_TELEGRAM_BOT_TOKEN kosong di .env',
        ] as $needle => $cause) {
            if (stripos($what, $needle) !== false) {
                return $cause;
            }
        }

        return str_contains($what, 'telegram_call_failed')
            ? 'Telegram tidak bisa dihubungi (koneksi server putus/lambat) atau error baru; cek laravel.log'
            : 'error di kode bot; cek stack trace di laravel.log';
    }

    private function ids(iterable $ids): string
    {
        $ids = collect($ids);
        $shown = $ids->take(self::MAX_IDS)->map(fn (string $id): string => '• '.e($id))->implode("\n");

        return $ids->count() > self::MAX_IDS ? $shown."\n• +".($ids->count() - self::MAX_IDS).' lainnya' : $shown;
    }
}
