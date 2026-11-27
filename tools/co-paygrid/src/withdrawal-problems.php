// Run by withdrawals.ts through "php artisan tinker". $P holds from and to (WIB dates).
// Read-only. Destination account numbers only group the failures and are never printed.
try { DB::statement('SET SESSION max_statement_time = 25'); } catch (\Throwable $e) {}
$from = \Carbon\CarbonImmutable::parse($P['from'].' 00:00:00', 'Asia/Jakarta')->utc();
$to = \Carbon\CarbonImmutable::parse($P['to'].' 00:00:00', 'Asia/Jakarta')->addDay()->utc();
$rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');
$wib = fn ($utc) => $utc ? \Carbon\CarbonImmutable::parse($utc, 'UTC')->setTimezone('Asia/Jakarta')->format('d/m H:i') : null;
$names = DB::table('merchants')->where('slug', 'not like', '%-demo')->pluck('name', 'id');
$period = fn () => DB::table('merchant_withdrawals')->whereIn('merchant_id', $names->keys())->where('gateway_created_at', '>=', $from)->where('gateway_created_at', '<', $to);
$oneHourAgo = now('UTC')->subHour();

$repeated = $period()->where('status', 'FAILED')
    ->selectRaw('merchant_id m, amount a, account_number acc, bank_name b, count(*) n, min(gateway_created_at) f, max(gateway_created_at) l')
    ->groupBy('merchant_id', 'amount', 'account_number', 'bank_name')->havingRaw('count(*) >= 20')->orderByRaw('count(*) desc')->limit(10)->get()
    ->map(fn ($r) => [
        'merchant' => $names[$r->m], 'nominal' => $rp($r->a), 'bank' => $r->b, 'gagal_ke_satu_rekening' => (int) $r->n,
        'pertama_wib' => $wib($r->f), 'terakhir_wib' => $wib($r->l), 'masih_terjadi_sejam_terakhir' => $r->l >= $oneHourAgo->format('Y-m-d H:i:s'),
    ]);

$highRate = $period()->selectRaw("merchant_id m, count(*) t, sum(status = 'FAILED') f")->groupBy('merchant_id')
    ->havingRaw("sum(status = 'FAILED') >= 20 and sum(status = 'FAILED') > count(*) / 2")->orderByRaw("sum(status = 'FAILED') desc")->limit(10)->get()
    ->map(fn ($r) => ['merchant' => $names[$r->m], 'gagal' => (int) $r->f, 'total' => (int) $r->t, 'persen_gagal' => round($r->f / $r->t * 100, 1)]);

// Pending for over an hour, within the last seven days.
$stuck = fn () => DB::table('merchant_withdrawals')->whereIn('merchant_id', $names->keys())->where('status', 'PENDING')
    ->where('gateway_created_at', '>=', now('UTC')->subDays(7))->where('gateway_created_at', '<', $oneHourAgo);
$pending = $stuck()->selectRaw('merchant_id m, count(*) n, sum(amount) a, min(gateway_created_at) f')->groupBy('merchant_id')->orderByRaw('count(*) desc')->limit(10)->get()
    ->map(fn ($r) => ['merchant' => $names[$r->m], 'jumlah' => (int) $r->n, 'nominal' => $rp($r->a), 'paling_lama_sejak_wib' => $wib($r->f)]);

echo PHP_EOL, 'REPORT:', json_encode([
    'periode_wib' => $P['from'].' s/d '.$P['to'],
    'gagal_berulang_ke_satu_rekening_min_20' => $repeated,
    'merchant_lebih_dari_separuh_gagal_min_20' => $highRate,
    'masih_pending_lama' => ['total' => $stuck()->count(), 'catatan' => 'pending lebih dari 1 jam, dalam 7 hari terakhir', 'per_merchant' => $pending],
    'cara_membaca' => 'Daftar kosong berarti tidak ada yang melewati batas itu. Alasan gagal tidak disimpan, jadi penyebab hanya dugaan. Toko demo tidak dihitung.',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
