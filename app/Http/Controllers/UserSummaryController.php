<?php

namespace App\Http\Controllers;

use App\Services\BotTele\ChatAnswer;
use App\Services\Navigation\MenuBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/** The "User Summary" role: a chat where questions about the group chats are answered by the local model. */
class UserSummaryController extends Controller
{
    public function index(ChatAnswer $answers): View
    {
        return view('paygrid.user-summary', [
            'groups' => $answers->groups(),
            'roleLabel' => 'User Summary',
            'menus' => app(MenuBuilder::class)->userSummary(),
            'active' => 'summary',
        ]);
    }

    public function ask(Request $request, ChatAnswer $answers): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:1000'],
            'group' => ['nullable', 'string', 'max:190'],
            'history' => ['nullable', 'array', 'max:12'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:6000'],
        ]);

        try {
            $answer = $answers->ask($data['question'], $data['history'] ?? [], $data['group'] ?? null);

            // The model writes Markdown. Raw HTML in it is dropped, so the page can show the result as it is.
            return response()->json([
                'answer' => $answer,
                'html' => Str::markdown($answer, ['html_input' => 'strip', 'allow_unsafe_links' => false]),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'AI sedang tidak bisa dihubungi. Coba lagi sebentar lagi.'], 502);
        }
    }
}
