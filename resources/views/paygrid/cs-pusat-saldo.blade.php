@extends('layouts.paygrid')

@section('content')
<div class="qris-hero">
    <div>
        <div class="eyebrow">CS Pusat</div>
        <h1>Laporan Saldo</h1>
    </div>
</div>

<section class="card qris-panel section">
    <div class="qris-toolbar">
        <h2>Update saldo dari grup WhatsApp</h2>
        <form method="get" class="export-status-group">
            <label>Tanggal<input type="date" name="date" value="{{ $date }}" onchange="this.form.submit()"></label>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table qris-table">
            <thead>
                <tr>
                    <th>DATE</th>
                    <th>Update Time</th>
                    <th>Username WA</th>
                    <th>No. Telepon</th>
                    @foreach($accounts as $account)<th>{{ $account }}</th>@endforeach
                    <th>Status Layanan</th>
                    <th>Catatan</th>
                    <th>PIC CS</th>
                </tr>
            </thead>
            <tbody>
                @forelse($reports as $lines)
                    @php($first = $lines->first())
                    <tr>
                        <td data-label="DATE">{{ $first->reported_at->timezone('Asia/Jakarta')->format('d/m/Y') }}</td>
                        <td data-label="Update Time">{{ $first->reported_at->timezone('Asia/Jakarta')->format('H:i') }}</td>
                        <td data-label="Username WA">{{ $first->reporter_name ?: '-' }}</td>
                        <td data-label="No. Telepon">{{ $first->reporter_phone ?: '-' }}</td>
                        @foreach($accounts as $account)
                            @php($line = $lines->firstWhere('account', $account))
                            <td data-label="{{ $account }}">{{ $line ? number_format($line->amount, 0, ',', '.') : '-' }}</td>
                        @endforeach
                        @php($detail = $details->get($first->message_id))
                        <td data-label="Status Layanan">@forelse($detail?->services ?? [] as $service){{ $service['name'] }}: {{ $service['status'] }}@if(! $loop->last)<br>@endif @empty - @endforelse</td>
                        <td data-label="Catatan">{{ $detail?->remarks ?: '-' }}</td>
                        <td data-label="PIC CS">{{ $detail?->pic ?: '-' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $accounts->count() + 7 }}" class="empty">Belum ada laporan saldo pada tanggal ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
