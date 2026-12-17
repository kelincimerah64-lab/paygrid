<?php

namespace App\Console\Commands;

use App\Models\BotPersonnel;
use App\Services\BotTele\BotTime;
use App\Services\BotTele\ChatLog;
use App\Services\BotTele\CsShiftFlow;
use App\Services\BotTele\TelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * At the end of every CS shift, tells the leaders how many times each of our people answered in the Telegram groups
 * where a merchant wrote during that shift. A group counts when it has at least one merchant message in the shift;
 * a reply is any message of ours in that group (the log keeps no reply links), and WhatsApp groups are left out.
 */
class BotTeleShiftReportCommand extends Command
{
    protected $signature = 'bottele:shift-report {--shift= : Report the latest finished run of this shift (1-3) instead of the one that just ended}';

    protected $description = 'Send the response report of the CS shift that just ended.';

    public function handle(TelegramClient $telegram): int
    {
        $window = $this->window();
        // Only the leaders named in the config get it, not everyone on the notify list.
        $chatIds = (array) config('bottele.shift_report_chat_ids');
        if ($window === null || (string) config('bottele.bot_token') === '' || $chatIds === []) {
            return self::SUCCESS;
        }
        [$shift, $start, $end] = $window;

        $report = $this->report($shift, $start, $end);
        foreach ($chatIds as $chatId) {
            $telegram->sendMessage($chatId, $report);
        }

        return self::SUCCESS;
    }

    /** @return array{int, CarbonImmutable, CarbonImmutable}|null shift, start and end; null when no shift ends this minute */
    private function window(): ?array
    {
        $starts = CsShiftFlow::starts();
        $now = BotTime::now();

        if ($this->option('shift') !== null) {
            $shift = (int) $this->option('shift');
            if ($shift < 1 || $shift > 3) {
                return null;
            }
            // The latest moment this shift ended, and the start of that run.
            $end = $now->setTimeFromTimeString($starts[$shift % 3]);
            if ($end->greaterThan($now)) {
                $end = $end->subDay();
            }
        } else {
            $ended = array_search($now->format('H:i'), array_map(fn (string $s) => substr($s, 0, 5), $starts), true);
            if ($ended === false) {
                return null;
            }
            $shift = $ended === 0 ? 3 : $ended;
            $end = $now->setTime((int) $now->format('H'), (int) $now->format('i'));
        }

        $start = $end->setTimeFromTimeString($starts[$shift - 1]);
        if ($start->greaterThanOrEqualTo($end)) {
            $start = $start->subDay();
        }

        return [$shift, $start, $end];
    }

    private function report(int $shift, CarbonImmutable $start, CarbonImmutable $end): string
    {
        $team = ChatLog::team();
        $rows = DB::connection('bottele')->table('bot_chat_log')
            ->where('created_at', '>=', $start->format(BotTime::FORMAT))
            ->where('created_at', '<', $end->format(BotTime::FORMAT))
            ->where('chat_id', 'not like', '%@%')
            ->get(['chat_id', 'user_id', 'username', 'name']);

        [$ours, $others] = $rows->partition(fn (object $m): bool => ChatLog::isTeam($team, $m->user_id, $m->username));
        $merchants = $others->filter(fn (object $m): bool => $m->user_id !== null);
        $merchantChats = $merchants->pluck('chat_id')->unique();

        // Replies per person, in the groups where a merchant wrote.
        $replies = $ours->whereIn('chat_id', $merchantChats->all())->filter(fn (object $m): bool => $m->user_id !== null)->groupBy('user_id');

        $staff = BotPersonnel::query()->active()->whereNotNull('telegram_user_id')->get()->keyBy(fn (BotPersonnel $p): string => (string) $p->telegram_user_id);
        // The CS of this shift are listed even with no reply; anyone else of ours only when they replied.
        $lines = $staff->filter(fn (BotPersonnel $p): bool => $p->department === 'cs' && (int) $p->shift === $shift)->keys()
            ->merge($replies->keys()->map(fn ($id): string => (string) $id))->unique()
            ->map(function (string $userId) use ($staff, $replies): array {
                $person = $staff->get($userId);

                return [
                    'name' => $person ? ($person->callsign ?: $person->name) : (string) ($replies->get($userId)?->first()->name ?: 'ID '.$userId),
                    'count' => $replies->get($userId)?->count() ?? 0,
                ];
            })
            ->sortByDesc('count')->values()
            ->map(fn (array $p, int $i): string => ($i + 1).'. '.e($p['name']).' : <b>'.$p['count'].'</b>');

        return '📊 <b>LAPORAN SHIFT '.$shift.'</b> ('.$start->format('H:i').' - '.$end->format('H:i').', '.$start->format('d/m/Y').")\n"
            .'Pesan merchant: '.$merchants->count().' di '.$merchantChats->count()." grup\n"
            .'Respons tim: <b>'.$replies->sum(fn ($group): int => $group->count())."</b>\n\n"
            .($lines->implode("\n") ?: 'Tidak ada respons tim di shift ini.');
    }
}
