<?php

namespace App\Http\Controllers;

use App\Models\BotTelegramContact;
use App\Services\Navigation\MenuBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** CS Pusat page "Daftar Bot Telegram": who the support bot trusts, counts and notifies, without touching .env. */
class BotDirectoryController extends Controller
{
    public function index(Request $request): View
    {
        return view('paygrid.cs-pusat-bot-directory', [
            'roleLabel' => 'CS Pusat',
            // Live's centerSupport() takes the user (per-user badges); the repo's takes none and ignores it.
            'menus' => app(MenuBuilder::class)->centerSupport($request->user()),
            'active' => 'bot-directory',
            'contacts' => BotTelegramContact::query()->orderBy('merchant_name')->orderBy('name')->orderBy('id')->get()->groupBy('role'),
            // Entries still set in .env by the tech team; shown so the page tells the whole story.
            'fromEnv' => [
                'notify' => array_values(array_unique(array_merge((array) config('bottele.password_sender_chat_ids'), (array) config('bottele.cs_points_report_chat_ids')))),
                'group' => (array) config('bottele.request_chat_ids'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['telegram_username' => ltrim(trim((string) $request->input('telegram_username')), '@') ?: null]);
        $role = $request->input('role');

        $data = $request->validate([
            'role' => ['required', Rule::in(BotTelegramContact::ROLES)],
            'telegram_username' => ['nullable', 'regex:/^[A-Za-z0-9_]{4,32}$/', Rule::prohibitedIf($role !== 'pic')],
            'telegram_user_id' => [$role === 'pic' ? 'required_without:telegram_username' : Rule::requiredIf($role !== 'group'), 'nullable', 'regex:/^\d{5,15}$/'],
            'chat_id' => [Rule::requiredIf($role === 'group'), 'nullable', 'regex:/^-\d{5,20}$/'],
            'merchant_name' => [Rule::requiredIf(in_array($role, ['pic', 'group'], true)), 'nullable', 'string', 'max:100'],
            'name' => [Rule::requiredIf(in_array($role, ['notify'], true)), 'nullable', 'string', 'max:100'],
        ], [
            'telegram_username.regex' => 'Username Telegram hanya huruf, angka, dan garis bawah (4-32 karakter).',
            'telegram_user_id.regex' => 'User ID Telegram harus angka.',
            'telegram_user_id.required_without' => 'Isi @username atau user ID Telegram.',
            'chat_id.regex' => 'Chat ID grup harus diawali tanda minus, contoh -1003585964805.',
        ]);

        $key = array_filter($data, fn ($value) => $value !== null);
        $label = ['pic' => 'PIC', 'notify' => 'Penerima notifikasi', 'group' => 'Grup'][$data['role']];
        if (BotTelegramContact::query()->where(collect($key)->except(['name', 'merchant_name'])->all())->exists()) {
            return back()->withInput()->withErrors(['contact' => $label.' ini sudah terdaftar.']);
        }

        BotTelegramContact::query()->create($key);

        return back()->with('status', $label.' berhasil ditambahkan.');
    }

    public function updateShifts(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'starts' => ['required', 'array', 'size:3'],
            'starts.*' => ['required', 'date_format:H:i', 'distinct'],
            'targets' => ['nullable', 'array', 'size:3'],
            'targets.*' => ['required', 'integer', 'min:0', 'max:99'],
        ], ['starts.*.date_format' => 'Jam shift harus berformat JJ:MM, contoh 08:00.', 'starts.*.distinct' => 'Jam mulai ketiga shift harus berbeda.']);

        DB::connection('bottele')->table('bot_settings')->updateOrInsert(['key' => 'cs_shift_starts'], ['value' => implode(',', $data['starts'])]);
        if (isset($data['targets'])) {
            DB::connection('bottele')->table('bot_settings')->updateOrInsert(['key' => 'cs_shift_targets'], ['value' => implode(',', $data['targets'])]);
        }

        return back()->with('status', 'Pengaturan shift CS disimpan.');
    }

    public function destroy(BotTelegramContact $contact): RedirectResponse
    {
        $contact->delete();

        return back()->with('status', 'Data berhasil dihapus.');
    }
}
