<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BotTele\BotTime;
use App\Services\BotTele\ChatLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The group chats the Telegram bot kept over the last hours, per group, for the daily summary Co PayGrid writes. */
class ChatDigestController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.saldo_reports.token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);

        $hours = min(max((int) $request->query('hours', 24), 1), 72);

        $rows = DB::connection('bottele')->table('bot_chat_log')
            ->where('created_at', '>=', BotTime::now()->subHours($hours)->format(BotTime::FORMAT))
            ->orderBy('created_at')
            ->get(['chat_id', 'chat_title', 'name', 'username', 'user_id', 'text', 'has_photo', 'image_text', 'created_at']);

        $team = ChatLog::team();

        $groups = $rows->groupBy('chat_id')->map(fn ($messages) => [
            'title' => (string) ($messages->first()->chat_title ?: 'Tanpa nama'),
            'messages' => $messages->map(fn ($m) => [
                // The bot already stores Jakarta wall-clock time, which is what the readers of the summary think in.
                'time' => BotTime::parse($m->created_at)->format('H:i'),
                'name' => ChatLog::sender($m->name, $m->username, $m->user_id),
                // Our own people (CS, Tech Support, the bosses) against the merchants.
                'team' => ChatLog::isTeam($team, $m->user_id, $m->username),
                'text' => (string) $m->text,
                'has_photo' => (bool) $m->has_photo,
                // What the AI read from the picture, when it has by now.
                'image_text' => $m->image_text,
            ])->values(),
        ])->values();

        return response()->json(['hours' => $hours, 'groups' => $groups]);
    }
}
