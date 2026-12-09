@extends('layouts.paygrid')

@php
    $sections = [
        'pic' => [
            'title' => 'PIC Merchant (Approved List)',
            'help' => 'Hanya PIC di daftar ini yang bisa request WL IP, Create User, dan Reset Password lewat chat grup. Request dari orang lain diabaikan bot. Cukup isi @username atau user ID.',
            'columns' => ['@Username', 'User ID', 'Merchant'],
        ],
        'cs' => [
            'title' => 'CS (Poin Reaksi)',
            'help' => 'CS di daftar ini mendapat 1 poin setiap ada reaksi dari merchant ke pesannya. Wajib user ID Telegram (cek lewat @userinfobot).',
            'columns' => ['Nama', 'User ID'],
        ],
        'notify' => [
            'title' => 'Penerima Notifikasi',
            'help' => 'Menerima chat pribadi dari bot: pengingat kirim password manual setelah Reset Password selesai, dan rekap poin CS tiap Senin 09.00. Orangnya wajib klik Start di bot @Merchant1_Support1_bot sekali.',
            'columns' => ['Nama', 'User ID'],
        ],
        'group' => [
            'title' => 'Grup Merchant',
            'help' => 'Bot membaca request WL IP / email di grup ini dan menulis nama merchant di tiket. Bot harus sudah dimasukkan ke grup dan dijadikan admin. Chat ID grup bisa dicek lewat @userinfobot.',
            'columns' => ['Nama Grup', 'Chat ID', 'Merchant'],
        ],
    ];
@endphp

@section('content')
<div class="qris-hero">
    <div>
        <div class="eyebrow">CS Pusat</div>
        <h1>Daftar Bot Telegram</h1>
    </div>
</div>

@if(session('status'))
    <section class="card pad section"><span class="badge ok">{{ session('status') }}</span></section>
@endif
@if($errors->any())
    <section class="card pad section"><span class="badge danger">{{ $errors->first() }}</span></section>
@endif

<section class="card qris-panel section" id="shift">
    <div class="qris-toolbar"><h2>Jam Shift CS</h2></div>
    <div class="pad">
        <div class="sub">Jam mulai tiap shift (WIB). Tiap shift berakhir saat shift berikutnya mulai; shift 3 lewat tengah malam. Dipakai perintah /botcs1, /botcs2, /botcs3 di Telegram.</div>
        <form method="post" action="{{ route('center-support.bot-directory.shifts') }}" class="section export-status-group">
            @csrf
            @foreach($shiftStarts as $i => $start)
                <label>Shift {{ $i + 1 }} mulai<input type="time" name="starts[]" required value="{{ old('starts.'.$i, $start) }}"></label>
            @endforeach
            <button class="btn primary">Simpan</button>
        </form>
    </div>
</section>

@foreach($sections as $role => $section)
    <section class="card qris-panel section" id="{{ $role }}">
        <div class="qris-toolbar"><h2>{{ $section['title'] }}</h2></div>
        <div class="pad">
            <div class="sub">{{ $section['help'] }}</div>
            <form method="post" action="{{ route('center-support.bot-directory.store') }}" class="section export-status-group">
                @csrf
                <input type="hidden" name="role" value="{{ $role }}">
                @if($role === 'pic')
                    <label>@Username<input name="telegram_username" placeholder="@ugcspga" value="{{ old('role') === 'pic' ? old('telegram_username') : '' }}"></label>
                    <label>atau User ID<input name="telegram_user_id" inputmode="numeric" placeholder="930873733" value="{{ old('role') === 'pic' ? old('telegram_user_id') : '' }}"></label>
                    <label>Merchant<input name="merchant_name" required placeholder="NP" value="{{ old('role') === 'pic' ? old('merchant_name') : '' }}"></label>
                @elseif($role === 'group')
                    <label>Nama Grup<input name="name" placeholder="NP x HG [Script]" value="{{ old('role') === 'group' ? old('name') : '' }}"></label>
                    <label>Chat ID<input name="chat_id" required placeholder="-1003585964805" value="{{ old('role') === 'group' ? old('chat_id') : '' }}"></label>
                    <label>Merchant<input name="merchant_name" required placeholder="NP" value="{{ old('role') === 'group' ? old('merchant_name') : '' }}"></label>
                @else
                    <label>Nama<input name="name" required placeholder="Resha Wijaya" value="{{ old('role') === $role ? old('name') : '' }}"></label>
                    <label>User ID<input name="telegram_user_id" required inputmode="numeric" placeholder="8305659435" value="{{ old('role') === $role ? old('telegram_user_id') : '' }}"></label>
                @endif
                <button class="btn primary">Tambah</button>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table qris-table">
                <thead><tr>@foreach($section['columns'] as $column)<th>{{ $column }}</th>@endforeach<th>Aksi</th></tr></thead>
                <tbody>
                    @forelse($contacts->get($role, collect()) as $contact)
                        <tr>
                            @if($role === 'pic')
                                <td data-label="@Username">{{ $contact->telegram_username ? '@'.$contact->telegram_username : '-' }}</td>
                                <td data-label="User ID">{{ $contact->telegram_user_id ?: '-' }}</td>
                                <td data-label="Merchant">{{ $contact->merchant_name }}</td>
                            @elseif($role === 'group')
                                <td data-label="Nama Grup">{{ $contact->name ?: '-' }}</td>
                                <td data-label="Chat ID">{{ $contact->chat_id }}</td>
                                <td data-label="Merchant">{{ $contact->merchant_name }}</td>
                            @else
                                <td data-label="Nama">{{ $contact->name ?: '-' }}</td>
                                <td data-label="User ID">{{ $contact->telegram_user_id }}</td>
                            @endif
                            <td data-label="Aksi">
                                <form method="post" action="{{ route('center-support.bot-directory.destroy', $contact) }}" onsubmit="return confirm('Hapus dari {{ $section['title'] }}?')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn compact-btn">Hapus</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($section['columns']) + 1 }}" class="empty">Belum ada data.</td></tr>
                    @endforelse
                    @foreach($fromEnv[$role] ?? [] as $id)
                        <tr>
                            @if($role === 'group')
                                <td data-label="Nama Grup">-</td><td data-label="Chat ID">{{ $id }}</td><td data-label="Merchant">-</td>
                            @else
                                <td data-label="Nama">-</td><td data-label="User ID">{{ $id }}</td>
                            @endif
                            <td data-label="Aksi"><span class="badge">Diatur tim teknis</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endforeach
@endsection
