<?php

namespace App\Http\Controllers;

use App\Services\BotTele\ChatAnswer;
use App\Services\Navigation\MenuBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/** The "User Summary" role: a chat where questions about the group chats are answered by the local model. */
class UserSummaryController extends Controller
{
    public function index(): View
    {
        return view('paygrid.user-summary', [
            'roleLabel' => 'User Summary',
            'menus' => app(MenuBuilder::class)->userSummary(),
            'active' => 'summary',
        ]);
    }

    public function ask(Request $request, ChatAnswer $answers): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:1000'],
            'history' => ['nullable', 'array', 'max:12'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:6000'],
        ]);

        try {
            return response()->json(['answer' => $answers->ask($data['question'], $data['history'] ?? [])]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'AI sedang tidak bisa dihubungi. Coba lagi sebentar lagi.'], 502);
        }
    }
}
