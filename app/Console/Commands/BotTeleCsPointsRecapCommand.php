<?php

namespace App\Console\Commands;

use App\Models\BotTelegramContact;
use App\Services\BotTele\BotTime;
use App\Services\BotTele\TelegramClient;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Sends last week's (Monday to Sunday) CS points to every notification recipient (page list + BOTTELE_CS_POINTS_REPORT_CHAT_IDS). */
class BotTeleCsPointsRecapCommand extends Command
{
    protected $signature = 'bottele:cs-points-recap';

    protected $description = 'Send the weekly CS reaction points recap.';

    public function handle(TelegramClient $telegram): int
    {
        $chatIds = BotTelegramContact::notifyChatIds('bottele.cs_points_report_chat_ids');
        if ((string) config('bottele.bot_token') === '' || $chatIds === []) {
            return self::SUCCESS;
        }

        $end = BotTime::now()->startOfWeek(CarbonInterface::MONDAY);
        $start = $end->subWeek();
        $db = DB::connection('bottele');

        $points = $db->table('bot_cs_points')
            ->where('created_at', '>=', $start->format(BotTime::FORMAT))
            ->where('created_at', '<', $end->format(BotTime::FORMAT))
            ->selectRaw('cs_user_id, COUNT(*) AS total')
            ->groupBy('cs_user_id')
            ->pluck('total', 'cs_user_id');

        // Every listed CS, named after their latest group message (or their id if they never wrote one).
        $names = $db->table('bot_cs_messages')->orderBy('created_at')->pluck('cs_name', 'cs_user_id');

        $lines = collect(BotTelegramContact::csUserIds())
            ->map(fn (string $userId): array => ['name' => $names[$userId] ?? 'ID '.$userId, 'points' => (int) ($points[$userId] ?? 0)])
            ->sortByDesc('points')
            ->values()
            ->map(fn (array $cs, int $i): string => ($i + 1).'. '.e($cs['name']).' : <b>'.$cs['points'].'</b> poin');

        $header = '⭐ <b>REKAP POIN CS</b>'."\n".$start->format('d/m').' – '.$end->subDay()->format('d/m/Y');
        foreach ($chatIds as $chatId) {
            $telegram->sendMessage($chatId, $header."\n\n".($lines->implode("\n") ?: 'Belum ada pesan CS yang tercatat.'));
        }

        return self::SUCCESS;
    }
}
