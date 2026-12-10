<?php

namespace App\Services\BotTele;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** CS shifts: a CS sends "absen", and /botcs1, /botcs2 or /botcs3 tags whoever checked in for that shift. */
class CsShiftFlow extends Flow
{
    /** Telegram only notifies the first few mentions of a message, so a bigger shift is split. */
    private const TAGS_PER_MESSAGE = 5;

    /** @return list<string> start time of shift 1, 2 and 3: as saved on the website, else from the config */
    public static function starts(): array
    {
        $saved = DB::connection('bottele')->table('bot_settings')->where('key', 'cs_shift_starts')->value('value');

        return $saved ? explode(',', $saved) : (array) config('bottele.cs_shift_starts');
    }

    /** @return list<int> how many people shift 1, 2 and 3 need: as saved on the website, else from the config */
    public static function targets(): array
    {
        $saved = DB::connection('bottele')->table('bot_settings')->where('key', 'cs_shift_targets')->value('value');

        return array_map('intval', $saved ? explode(',', $saved) : (array) config('bottele.cs_shift_targets'));
    }

    public function checkIn(array $u): void
    {
        $now = BotTime::now();
        $name = $this->displayName($u) ?: (string) $u['user_id'];

        DB::connection('bottele')->table('bot_cs_attendances')->updateOrInsert(
            ['user_id' => $u['user_id']],
            ['name' => $name, 'check_in_at' => $now->format(BotTime::FORMAT)],
        );

        // The shift follows the clock; arriving a little early counts for the shift about to start.
        $at = $now->addMinutes((int) config('bottele.cs_shift_early_minutes'));
        $shift = collect([1, 2, 3])->first(fn (int $n): bool => $at->lessThan($this->window($n, $at)[1]));

        $this->telegram->sendMessage($u['chat_id'], '✅ <b>'.e($name).'</b> absen CS shift '.$shift.' ('.$now->format('H:i').' WIB)');
    }

    public function tag(array $u, int $shift): void
    {
        $now = BotTime::now();
        $early = (int) config('bottele.cs_shift_early_minutes');
        [$start, $end] = $this->window($shift, $now->addMinutes($early));
        $hours = $start->format('H:i').' - '.$end->format('H:i');

        // A shift that is over tags nobody, so people who went home are not pinged.
        $team = $now->greaterThanOrEqualTo($end) ? collect() : DB::connection('bottele')->table('bot_cs_attendances')
            ->where('check_in_at', '>=', $start->subMinutes($early)->format(BotTime::FORMAT))
            ->where('check_in_at', '<', $end->subMinutes($early)->format(BotTime::FORMAT))
            ->orderBy('check_in_at')
            ->get();

        if ($team->isEmpty()) {
            $this->telegram->sendMessage($u['chat_id'], "CS shift {$shift} ({$hours}): belum ada yang absen.");

            return;
        }

        foreach ($team->chunk(self::TAGS_PER_MESSAGE) as $chunk) {
            $tags = $chunk->map(fn (object $cs): string => '<a href="tg://user?id='.$cs->user_id.'">'.e($cs->name).'</a>')->implode(', ');
            $this->telegram->sendMessage($u['chat_id'], "🔔 CS shift {$shift} ({$hours}): {$tags}");
        }
    }

    /**
     * The latest run of a shift that has started by $at. It ends where the next shift starts.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function window(int $shift, CarbonImmutable $at): array
    {
        $starts = self::starts();
        $start = $at->setTimeFromTimeString($starts[$shift - 1]);
        if ($start->greaterThan($at)) {
            $start = $start->subDay();
        }
        $end = $start->setTimeFromTimeString($starts[$shift % 3]);
        if ($end->lessThanOrEqualTo($start)) {
            $end = $end->addDay();
        }

        return [$start, $end];
    }
}
