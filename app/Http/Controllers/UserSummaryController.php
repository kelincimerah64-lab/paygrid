<?php

namespace App\Http\Controllers;

use App\Models\User;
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
    /** The summary role and superadmin, plus the MA accounts named in USER_SUMMARY_MA_USERNAMES (this page reads the chats of every merchant group, so MA is not opened to all). */
    public static function allows(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (in_array($user->role, ['user_summary', 'superadmin'], true)) {
            return true;
        }

        $names = array_filter(array_map(fn (string $name): string => strtolower(trim($name)), explode(',', (string) config('services.user_summary.ma_usernames'))));

        return $user->role === 'ma' && $names !== [] && in_array(strtolower((string) $user->username), $names, true);
    }

    public function index(Request $request, ChatAnswer $answers): View
    {
        abort_unless(self::allows($request->user()), 403);
        $isMa = $request->user()->role === 'ma';

        return view('paygrid.user-summary', [
            'groups' => $answers->groups(),
            'roleLabel' => $isMa ? 'MA' : 'User Summary',
            'menus' => $isMa ? app(MenuBuilder::class)->ma() : app(MenuBuilder::class)->userSummary(),
            'active' => 'summary',
        ]);
    }

    public function ask(Request $request, ChatAnswer $answers): JsonResponse
    {
        abort_unless(self::allows($request->user()), 403);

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
