@extends('layouts.paygrid')

@php
    $shiftNames = [1 => 'Shift 1', 2 => 'Shift 2', 3 => 'Shift 3'];
    $hours = fn (int $n): string => $shiftStarts[$n - 1].' - '.$shiftStarts[$n % 3];
    $shiftOf = function ($person) use ($todayShifts): string {
        $shift = $todayShifts[$person->id] ?? null;

        return $shift === 0 ? 'OFF' : ($shift ? 'Shift '.$shift : '-');
    };
    $query = fn (array $extra = []) => array_filter(array_merge(request()->only(['q', 'department', 'status', 'page', 'week']), $extra), fn ($v) => $v !== null && $v !== '');
    $form = $selected ?? null;
    $showForm = $adding || $selected;
    $value = fn (string $field, $default = '') => old($field, $form?->{$field} ?? $default);
@endphp

@section('content')
<style>
    .pp-cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
    .pp-card { display: flex; gap: 12px; align-items: center; padding: 16px; }
    .pp-card .num { font-size: 26px; font-weight: 700; line-height: 1.1; }
    .pp-card .sub { margin: 2px 0 0; }
    .pp-main { display: grid; grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr); gap: 14px; align-items: start; }
    .pp-filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; padding: 14px 16px; }
    .pp-filters label { display: grid; gap: 4px; font-size: 12px; }
    .pp-pill { display: inline-block; padding: 2px 10px; border-radius: 6px; font-size: 12px; font-weight: 600; }
    .pp-cs { background: #fde8e8; color: #b42318; } .pp-tech { background: #e0ecff; color: #1d4ed8; }
    .pp-s1 { background: #dcfce7; color: #166534; } .pp-s2 { background: #fef3c7; color: #92400e; } .pp-s3 { background: #dbeafe; color: #1e40af; } .pp-off { background: #eee; color: #555; }
    .pp-on { background: #dcfce7; color: #166534; } .pp-inactive { background: #eee; color: #555; }
    .pp-error { border: 1px solid #f5c2c0; background: #fdecec; color: #b42318; border-radius: 8px; padding: 10px 12px; font-size: 13px; font-weight: 600; }
    .pp-error ul { margin: 4px 0 0; padding-left: 18px; }
    .pp-form { display: grid; gap: 10px; padding: 16px; }
    .pp-form label { display: grid; gap: 4px; font-size: 12px; }
    .pp-form .two { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .pp-shifts { display: grid; grid-template-columns: minmax(220px, 280px) minmax(0, 1fr); gap: 14px; padding: 16px; align-items: start; }
    .pp-shiftbox { border-radius: 10px; padding: 10px 14px; margin-bottom: 10px; }
    .pp-grid { width: 100%; border-collapse: collapse; font-size: 13px; }
    .pp-grid th, .pp-grid td { border: 1px solid #e5e7eb; padding: 8px; text-align: center; vertical-align: middle; }
    .pp-names { margin-top: 4px; font-size: 10.5px; line-height: 1.35; color: #475569; font-weight: 500; }
    /* Smaller type, and names may wrap, so the whole table fits its section without a sideways scroll. */
    .pp-people { font-size: 11px; }
    .pp-people th { font-size: 9px; letter-spacing: .04em; padding-left: 5px; padding-right: 5px; }
    .pp-people td { white-space: normal; padding: 6px 5px; font-size: 11px; }
    .pp-people .btn { padding: 3px 8px; font-size: 11px; }
    .pp-ok { color: #166534; font-weight: 700; } .pp-low { color: #b45309; font-weight: 700; }
    .pp-today { background: #fff7ed; }
    @media (max-width: 1000px) { .pp-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } .pp-main, .pp-shifts { grid-template-columns: 1fr; } }
</style>

<div class="qris-hero">
    <div>
        <div class="eyebrow">CS Pusat</div>
        <h1>CS &amp; Tech Support Management</h1>
        <div class="sub">Data personel, jadwal shift, dan operasional tim.</div>
    </div>
    <div class="export-status-group">
        <a class="btn primary" href="{{ route('center-support.personnel', ['person' => 'new']) }}#personel">+ Tambah Personel</a>
        <a class="btn" href="#jadwal">Atur Jadwal</a>
    </div>
</div>

@if(session('status'))
    <section class="card pad section"><span class="badge ok">{{ session('status') }}</span></section>
@endif
@if($errors->any())
    <section class="card pad section"><span class="badge danger">{{ $errors->first() }}</span></section>
@endif

<div class="pp-cards section">
    <div class="card pp-card"><div><div class="sub">Total Personel</div><div class="num">{{ $totals['all'] }}</div><div class="sub">CS: {{ $totals['cs'] }} | Tech Support: {{ $totals['tech'] }}</div></div></div>
    <div class="card pp-card"><div><div class="sub">Aktif Hari Ini</div><div class="num">{{ $activeToday }}</div><div class="sub">dari {{ $totals['all'] }} personel (tidak libur)</div></div></div>
    <div class="card pp-card"><div><div class="sub">Shift Coverage Hari Ini</div><div class="num">{{ $coverage }} / 3</div><div class="sub">shift yang sudah memenuhi target</div></div></div>
    <div class="card pp-card"><div><div class="sub">Sedang Bertugas</div><div class="num">Shift {{ $currentShift }}</div><div class="sub">{{ $hours($currentShift) }} | {{ $onShiftNow }} orang</div></div></div>
</div>

<div class="pp-main section" id="personel">
    <section class="card qris-panel">
        <div class="qris-toolbar"><h2>Database Personel</h2></div>
        <form method="get" class="pp-filters">
            <label>Cari<input name="q" value="{{ $filters['q'] }}" placeholder="Nama, callsign, ID, atau nomor"></label>
            <label>Departemen
                <select name="department">
                    <option value="">Semua</option>
                    @foreach(\App\Models\BotPersonnel::DEPARTMENTS as $key => $label)<option value="{{ $key }}" @selected($filters['department'] === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <label>Status
                <select name="status">
                    <option value="active" @selected($filters['status'] === 'active')>Aktif</option>
                    <option value="inactive" @selected($filters['status'] === 'inactive')>Nonaktif</option>
                    <option value="all" @selected($filters['status'] === 'all')>Semua</option>
                </select>
            </label>
            <button class="btn">Cari</button>
        </form>
        <div class="table-wrap">
            <table class="table qris-table pp-people">
                <thead>
                    <tr><th>ID</th><th>Nama Lengkap</th><th>Callsign</th><th>Departemen</th><th>Posisi</th><th>Shift Hari Ini</th><th>Status</th><th>Aksi</th></tr>
                </thead>
                <tbody>
                    @forelse($people as $person)
                        <tr @if($selected?->id === $person->id) style="background:#fff7ed" @endif>
                            <td data-label="ID">{{ $person->employeeId() }}</td>
                            <td data-label="Nama Lengkap"><a href="{{ route('center-support.personnel', $query(['person' => $person->id])) }}#personel"><strong>{{ $person->name }}</strong></a></td>
                            <td data-label="Callsign">{{ $person->callsign ?: '-' }}</td>
                            <td data-label="Departemen"><span class="pp-pill {{ $person->department === 'tech' ? 'pp-tech' : 'pp-cs' }}">{{ $person->department === 'tech' ? 'Tech' : 'CS' }}</span></td>
                            <td data-label="Posisi">{{ $person->position ?: '-' }}</td>
                            @php($today = $shiftOf($person))
                            <td data-label="Shift Hari Ini"><span class="pp-pill {{ $today === 'OFF' ? 'pp-off' : (['Shift 1' => 'pp-s1', 'Shift 2' => 'pp-s2', 'Shift 3' => 'pp-s3'][$today] ?? 'pp-off') }}">{{ $today }}</span></td>
                            <td data-label="Status"><span class="pp-pill {{ $person->status === 'active' ? 'pp-on' : 'pp-inactive' }}">{{ $person->status === 'active' ? 'Aktif' : 'Nonaktif' }}</span></td>
                            <td data-label="Aksi"><a class="btn compact-btn" href="{{ route('center-support.personnel', $query(['person' => $person->id])) }}#personel">Ubah</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty">Belum ada personel. Klik "Tambah Personel".</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="pad">{{ $people->fragment('personel')->links('pagination::simple-tailwind') }}</div>
    </section>

    <section class="card qris-panel">
        <div class="qris-toolbar"><h2>@if($selected){{ $selected->name }} <span class="sub">({{ $selected->employeeId() }})</span>@else Tambah Personel @endif</h2></div>
        @if($showForm)
            <form method="post" class="pp-form" action="{{ $selected ? route('center-support.personnel.update', $selected) : route('center-support.personnel.store') }}">
                @csrf
                @if($errors->any())<div class="pp-error">Belum tersimpan:<ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                <label>Nama lengkap<input name="name" required maxlength="100" value="{{ $value('name') }}"></label>
                <div class="two">
                    <label>Callsign<input name="callsign" maxlength="50" value="{{ $value('callsign') }}"></label>
                    <label>Departemen
                        <select name="department">@foreach(\App\Models\BotPersonnel::DEPARTMENTS as $key => $label)<option value="{{ $key }}" @selected($value('department', 'cs') === $key)>{{ $label }}</option>@endforeach</select>
                    </label>
                </div>
                @php($position = (string) $value('position'))
                <label>Posisi
                    <select name="position">
                        <option value="">Pilih</option>
                        @foreach(\App\Models\BotPersonnel::POSITIONS as $choice)<option value="{{ $choice }}" @selected($position === $choice)>{{ $choice }}</option>@endforeach
                        @if($position !== '' && ! in_array($position, \App\Models\BotPersonnel::POSITIONS, true))<option value="{{ $position }}" selected>{{ $position }} (lama)</option>@endif
                    </select>
                </label>
                <div class="two">
                    <label>Nomor WhatsApp<input name="phone" inputmode="numeric" placeholder="081952023038" value="{{ $value('phone') }}"></label>
                    <label>Shift biasa
                        <select name="shift">
                            <option value="">-</option>
                            @foreach([1, 2, 3] as $n)<option value="{{ $n }}" @selected((string) $value('shift') === (string) $n)>Shift {{ $n }} ({{ $hours($n) }})</option>@endforeach
                        </select>
                    </label>
                </div>
                <div class="two">
                    <label>User ID Telegram<input name="telegram_user_id" inputmode="numeric" placeholder="8305659435" value="{{ $value('telegram_user_id') }}"></label>
                    <label>@Username Telegram<input name="telegram_username" placeholder="@naela" value="{{ $value('telegram_username') }}"></label>
                </div>
                <div class="two">
                    <label>Tanggal bergabung<input type="date" name="joined_at" value="{{ old('joined_at', $form?->joined_at?->format('Y-m-d')) }}"></label>
                    <label>Status
                        <select name="status"><option value="active" @selected($value('status', 'active') === 'active')>Aktif</option><option value="inactive" @selected($value('status', 'active') === 'inactive')>Nonaktif</option></select>
                    </label>
                </div>
                <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="is_leader" value="1" @checked(old('is_leader', $form?->is_leader))> Leader shift</label>
                <div class="sub">Dengan User ID Telegram, orang ini ikut /absen dan /botcs di bot, dan dikenali di Laporan Saldo lewat nomor WhatsApp. Nonaktif = tidak ditag dan tidak dihitung.</div>
                <div class="export-status-group">
                    <button class="btn primary">{{ $selected ? 'Simpan' : 'Tambah' }}</button>
                    <a class="btn" href="{{ route('center-support.personnel', $query(['person' => null])) }}#personel">Tutup</a>
                </div>
            </form>
        @else
            <div class="pad sub">Pilih nama di tabel untuk melihat atau mengubah datanya, atau klik "Tambah Personel".</div>
        @endif
    </section>
</div>

<section class="card qris-panel section" id="jadwal">
    <div class="qris-toolbar"><h2>Shift / Jadwal</h2></div>
    <div class="pp-shifts">
        <div>
            <h3 style="margin:0 0 10px">Konfigurasi Shift</h3>
            @foreach([1 => 'pp-s1', 2 => 'pp-s2', 3 => 'pp-s3'] as $n => $class)
                <div class="pp-shiftbox {{ $class }}"><strong>Shift {{ $n }}</strong><br>{{ $hours($n) }} ({{ $shiftTargets[$n - 1] }} orang)</div>
            @endforeach
            <form method="post" action="{{ route('center-support.bot-directory.shifts') }}" class="pp-form" style="padding:0">
                @csrf
                @foreach($shiftStarts as $i => $start)
                    <div class="two">
                        <label>Shift {{ $i + 1 }} mulai<input type="time" name="starts[]" required value="{{ $start }}"></label>
                        <label>Target orang<input type="number" name="targets[]" min="0" max="99" required value="{{ $shiftTargets[$i] }}"></label>
                    </div>
                @endforeach
                <div class="sub">Jam mulai (WIB) dipakai juga oleh /botcs1, /botcs2, /botcs3 di Telegram. Tiap shift berakhir saat shift berikutnya mulai.</div>
                <button class="btn primary">Simpan Konfigurasi</button>
            </form>
        </div>

        <div>
            <div class="qris-toolbar" style="padding:0 0 10px">
                <h3 style="margin:0">{{ $weekStart->translatedFormat('d M') }} - {{ $weekStart->addDays(6)->translatedFormat('d M Y') }}</h3>
                <div class="export-status-group">
                    <a class="btn compact-btn" href="{{ route('center-support.personnel', $query(['week' => $weekStart->subWeek()->toDateString()])) }}#jadwal">&laquo; Minggu lalu</a>
                    <a class="btn compact-btn" href="{{ route('center-support.personnel', $query(['week' => null])) }}#jadwal">Minggu ini</a>
                    <a class="btn compact-btn" href="{{ route('center-support.personnel', $query(['week' => $weekStart->addWeek()->toDateString()])) }}#jadwal">Minggu depan &raquo;</a>
                </div>
            </div>
            <div class="table-wrap">
                <table class="pp-grid">
                    <thead>
                        <tr><th>Shift</th>@foreach($week as $day)<th class="{{ $day['date']->isToday() ? 'pp-today' : '' }}">{{ $day['date']->translatedFormat('D') }}<br><span class="sub">{{ $day['date']->format('d/m') }}</span></th>@endforeach</tr>
                    </thead>
                    <tbody>
                        @foreach([1, 2, 3] as $n)
                            <tr>
                                <th>Shift {{ $n }}<br><span class="sub">{{ $hours($n) }}</span></th>
                                @foreach($week as $day)
                                    @php($cell = $day['shifts'][$n])
                                    <td class="{{ $day['date']->isToday() ? 'pp-today' : '' }}">
                                        <span class="{{ $cell['count'] >= $cell['target'] ? 'pp-ok' : 'pp-low' }}">{{ $cell['count'] }} / {{ $cell['target'] }}</span><br>
                                        <span class="sub">{{ $cell['leader'] ? 'Leader: '.$cell['leader'] : '' }}</span>
                                        @if($cell['names']->isNotEmpty())<div class="pp-names">{{ $cell['names']->implode(', ') }}</div>@endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                        <tr>
                            <th>OFF</th>
                            @foreach($week as $day)<td class="{{ $day['date']->isToday() ? 'pp-today' : '' }}">{{ $day['off'] ?: '-' }}</td>@endforeach
                        </tr>
                    </tbody>
                </table>
            </div>

            <form method="post" action="{{ route('center-support.personnel.schedule') }}" class="section export-status-group">
                @csrf
                <label>Personel
                    <select name="personnel_id" required>
                        <option value="">Pilih</option>
                        @foreach($schedulePeople as $person)<option value="{{ $person->id }}" @selected((string) old('personnel_id') === (string) $person->id)>{{ $person->name }} ({{ $person->employeeId() }})</option>@endforeach
                    </select>
                </label>
                <label>Dari<input type="date" name="from" required value="{{ old('from', $weekStart->toDateString()) }}"></label>
                <label>Sampai<input type="date" name="to" value="{{ old('to') }}"></label>
                <label>Shift
                    <select name="shift" required>
                        <option value="1">Shift 1</option><option value="2">Shift 2</option><option value="3">Shift 3</option>
                        <option value="0">Libur (OFF)</option><option value="default">Kembali ke shift biasa</option>
                    </select>
                </label>
                <button class="btn primary">Simpan Jadwal</button>
            </form>
            <div class="sub">Tiap orang punya shift biasa (diisi di datanya). Form ini hanya untuk hari yang berbeda: pindah shift atau libur. Orang tanpa shift biasa tidak dihitung di tabel.</div>
        </div>
    </div>
</section>
@endsection
