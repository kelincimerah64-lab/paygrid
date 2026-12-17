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
        <h2>Daily Balance Report</h2>
        <form method="get" class="export-status-group">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <label>Tanggal<input type="date" name="date" value="{{ $date }}" onchange="this.form.submit()"></label>
        </form>
    </div>
    <div class="export-status-group" style="margin-bottom:12px">
        <a class="btn compact-btn {{ $tab === 'saldo' ? 'primary' : '' }}" href="{{ route('center-support.balance-report', ['date' => $date]) }}">Saldo</a>
        <a class="btn compact-btn {{ $tab === 'status' ? 'primary' : '' }}" href="{{ route('center-support.balance-report', ['date' => $date, 'tab' => 'status']) }}">Status Layanan</a>
    </div>
    <div class="table-wrap">
        <table class="table qris-table">
            <thead>
                @if($tab === 'saldo' && collect($groups)->contains(fn ($run) => $run[0] !== ''))
                    <tr>
                        <th colspan="3"></th>
                        @foreach($groups as [$label, $span])<th colspan="{{ $span }}" style="text-align:center">{{ $label }}</th>@endforeach
                    </tr>
                @endif
                <tr>
                    <th>DATE</th>
                    <th>Update Time</th>
                    <th>USERNAME</th>
                    @if($tab === 'saldo')
                        @foreach($headers as $head)<th style="text-align:right">{{ $head[0] }}@if($head[1])<br><span style="font-weight:500">{{ $head[1] }}</span>@endif</th>@endforeach
                    @else
                        <th>Status Layanan</th>
                        <th>Catatan</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($reports as $lines)
                    @php($first = $lines->first())
                    <tr>
                        <td data-label="DATE">{{ $first->reported_at->timezone('Asia/Jakarta')->format('d/m/Y') }}</td>
                        <td data-label="Update Time">{{ $first->reported_at->timezone('Asia/Jakarta')->format('H:i') }}</td>
                        <td data-label="Username">{{ $csNames[$first->reporter_phone] ?? '' }}</td>
                        @if($tab === 'saldo')
                        @foreach($accounts as $account)
                            @php($line = $lines->firstWhere('account', $account))
                            <td data-label="{{ $headers[$loop->index][0] }} {{ $headers[$loop->index][1] }}" style="text-align:right">{{ $line ? number_format($line->amount, 0, ',', '.') : '-' }}</td>
                        @endforeach
                        @else
                        @php($detail = $details->get($first->message_id))
                        <td data-label="Status Layanan">@forelse($detail?->services ?? [] as $service)<div style="display:flex; justify-content:space-between; align-items:center; gap:18px; min-width:230px; padding:2px 0"><span>{{ $serviceLabels[mb_strtolower(trim($service['name']))] ?? $service['name'] }}</span><span class="badge {{ strtoupper($service['status']) === 'AMAN' ? 'ok' : 'danger' }}">{{ $service['status'] }}</span></div>@empty - @endforelse</td>
                        <td data-label="Catatan">{{ $detail?->remarks ?: '-' }}</td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $tab === 'saldo' ? $accounts->count() + 3 : 4 }}" class="empty">Belum ada laporan saldo pada tanggal ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
