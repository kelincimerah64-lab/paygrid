<?php

namespace App\Http\Controllers;

use App\Models\BotPersonnel;
use App\Services\BotTele\CsShiftFlow;
use App\Services\Navigation\MenuBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** CS Pusat page "CS & Tech Support": who is on the team, and which shift each person works. */
class SupportPersonnelController extends Controller
{
    private const ZONE = 'Asia/Jakarta';

    public function index(Request $request): View
    {
        $today = CarbonImmutable::now(self::ZONE)->startOfDay();
        $starts = CsShiftFlow::starts();
        $targets = CsShiftFlow::targets();
        $status = in_array($request->query('status'), ['active', 'inactive', 'all'], true) ? $request->query('status') : 'active';

        $people = BotPersonnel::query()
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(in_array($request->query('department'), array_keys(BotPersonnel::DEPARTMENTS), true), fn ($q) => $q->where('department', $request->query('department')))
            ->when(trim((string) $request->query('q')) !== '', function ($q) use ($request) {
                $like = '%'.trim((string) $request->query('q')).'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('callsign', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('id', ltrim(preg_replace('/\D/', '', (string) $request->query('q')), '0') ?: 0));
            })
            ->orderBy('department')->orderBy('name')->orderBy('id')
            ->paginate(10)->withQueryString();

        $active = BotPersonnel::query()->active()->get();
        $todayShifts = BotPersonnel::shiftsOn($today);

        // Before the first shift starts, the night shift of yesterday is still on.
        $now = CarbonImmutable::now(self::ZONE);
        $beforeFirst = $now->format('H:i') < $starts[0];
        $currentShift = collect([1, 2, 3])->last(fn (int $n): bool => $now->format('H:i') >= $starts[$n - 1]) ?? 3;
        $onShiftNow = collect($beforeFirst ? BotPersonnel::shiftsOn($today->subDay()) : $todayShifts)->filter(fn ($shift) => $shift === $currentShift)->count();

        $monday = $this->weekStart($request->query('week'), $today);
        $week = collect(range(0, 6))->map(function (int $offset) use ($monday, $active, $targets): array {
            $day = $monday->addDays($offset);
            $shifts = BotPersonnel::shiftsOn($day);

            return [
                'date' => $day,
                'shifts' => collect([1, 2, 3])->mapWithKeys(fn (int $n): array => [$n => [
                    'count' => collect($shifts)->filter(fn ($shift) => $shift === $n)->count(),
                    'target' => $targets[$n - 1],
                    'leader' => ($leader = $active->first(fn (BotPersonnel $p): bool => $p->is_leader && ($shifts[$p->id] ?? null) === $n)) ? ($leader->callsign ?: $leader->name) : null,
                    // Callsign, or the name when there is none, sorted so the list does not move between days.
                    'names' => $active->filter(fn (BotPersonnel $p): bool => ($shifts[$p->id] ?? null) === $n)->map(fn (BotPersonnel $p): string => $p->callsign ?: $p->name)->sort()->values(),
                ]]),
                'off' => collect($shifts)->filter(fn ($shift) => $shift === 0)->count(),
            ];
        });

        $selected = $request->query('person') === 'new' ? null : BotPersonnel::query()->find($request->query('person'));

        return view('paygrid.cs-pusat-personnel', [
            'roleLabel' => 'CS Pusat',
            'menus' => app(MenuBuilder::class)->centerSupport($request->user()),
            'active' => 'personnel',
            'people' => $people,
            'filters' => ['q' => (string) $request->query('q'), 'department' => (string) $request->query('department'), 'status' => $status],
            'selected' => $selected,
            'adding' => $request->query('person') === 'new',
            'totals' => ['all' => $active->count(), 'cs' => $active->where('department', 'cs')->count(), 'tech' => $active->where('department', 'tech')->count()],
            'activeToday' => collect($todayShifts)->filter(fn ($shift) => in_array($shift, [1, 2, 3], true))->count(),
            'todayShifts' => $todayShifts,
            'coverage' => collect([1, 2, 3])->filter(fn (int $n): bool => collect($todayShifts)->filter(fn ($shift) => $shift === $n)->count() >= $targets[$n - 1])->count(),
            'currentShift' => $currentShift,
            'onShiftNow' => $onShiftNow,
            'shiftStarts' => $starts,
            'shiftTargets' => $targets,
            'week' => $week,
            'weekStart' => $monday,
            'schedulePeople' => $active->sortBy('name')->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $person = BotPersonnel::query()->create($this->validated($request));

        return redirect()->route('center-support.personnel', ['person' => $person->id])->with('status', $person->name.' ditambahkan.');
    }

    public function update(Request $request, BotPersonnel $person): RedirectResponse
    {
        $person->update($this->validated($request, $person));

        return redirect()->route('center-support.personnel', ['person' => $person->id])->with('status', $person->name.' disimpan.');
    }

    /** Sets one shift (or a day off, or back to the usual shift) for a person over a range of days. */
    public function schedule(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'personnel_id' => ['required', 'integer', 'exists:bottele.bot_personnel,id'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'shift' => ['required', Rule::in(['default', '0', '1', '2', '3'])],
        ], ['to.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal mulai.']);

        $from = CarbonImmutable::parse($data['from'], self::ZONE);
        $to = CarbonImmutable::parse($data['to'] ?? $data['from'], self::ZONE);
        if ($from->diffInDays($to) > 62) {
            return back()->withInput()->withErrors(['to' => 'Paling lama 62 hari sekali atur.']);
        }

        $table = DB::connection('bottele')->table('bot_personnel_schedule');
        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $key = ['personnel_id' => $data['personnel_id'], 'date' => $day->toDateString()];
            $data['shift'] === 'default' ? $table->where($key)->delete() : $table->updateOrInsert($key, ['shift' => (int) $data['shift']]);
        }

        return redirect()->route('center-support.personnel', ['week' => $from->toDateString()])->with('status', 'Jadwal disimpan.')->withFragment('jadwal');
    }

    private function validated(Request $request, ?BotPersonnel $person = null): array
    {
        $request->merge([
            'phone' => BotPersonnel::normalizePhone($request->input('phone')),
            'telegram_username' => ltrim(trim((string) $request->input('telegram_username')), '@') ?: null,
            'is_leader' => $request->boolean('is_leader'),
        ]);

        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'callsign' => ['nullable', 'string', 'max:50'],
            'department' => ['required', Rule::in(array_keys(BotPersonnel::DEPARTMENTS))],
            // One of the dropdown choices, or the value the person already has (older entries were typed freely and must stay editable).
            'position' => ['nullable', Rule::in(array_filter([...BotPersonnel::POSITIONS, $person?->position]))],
            'phone' => ['nullable', 'regex:/^\d{8,15}$/', Rule::unique('bottele.bot_personnel', 'phone')->ignore($person?->id)],
            'telegram_user_id' => ['nullable', 'regex:/^\d{5,15}$/', Rule::unique('bottele.bot_personnel', 'telegram_user_id')->ignore($person?->id)],
            'telegram_username' => ['nullable', 'regex:/^[A-Za-z0-9_]{4,32}$/'],
            'shift' => ['nullable', Rule::in([1, 2, 3])],
            'is_leader' => ['boolean'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'joined_at' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'phone.regex' => 'Nomor WhatsApp harus 8-15 angka, contoh 081952023038.',
            'phone.unique' => 'Nomor WhatsApp ini sudah terdaftar di orang lain.',
            'telegram_user_id.regex' => 'User ID Telegram harus angka (cek lewat @userinfobot).',
            'telegram_user_id.unique' => 'User ID Telegram ini sudah terdaftar di orang lain.',
            'telegram_username.regex' => 'Username Telegram hanya huruf, angka, dan garis bawah (4-32 karakter).',
        ]);
    }

    /** The Monday of the week that holds the requested day (today when it is missing or not a date). */
    private function weekStart(mixed $requested, CarbonImmutable $today): CarbonImmutable
    {
        $day = is_string($requested) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $requested) === 1 ? rescue(fn () => CarbonImmutable::parse($requested, self::ZONE), null, false) : null;

        return ($day ?: $today)->startOfWeek();
    }
}
