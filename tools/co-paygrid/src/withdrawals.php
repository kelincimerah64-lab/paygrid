// Run by withdrawals.ts through "php artisan tinker". $P holds from, to (WIB dates) and a merchant name.
// Read-only. Destination account numbers are used only to count destinations and are never printed.
$say = function (array $out) {
    echo PHP_EOL, 'REPORT:', json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
};
try { DB::statement('SET SESSION max_statement_time = 25'); } catch (\Throwable $e) {}

$found = DB::table('merchants')->where('name', $P['merchant'])->get(['id', 'name', 'gateway', 'merchant_type']);
if ($found->isEmpty()) {
    $found = DB::table('merchants')->where('name', 'like', '%'.addcslashes($P['merchant'], '%_\\').'%')->orderBy('name')->limit(10)->get(['id', 'name', 'gateway', 'merchant_type']);
}
if ($found->count() !== 1) {
    $say($found->isEmpty()
        ? ['hasil' => 'Merchant tidak ditemukan.']
        : ['hasil' => 'Lebih dari satu merchant cocok. Minta pengirim memilih salah satu.', 'pilihan' => $found->pluck('name')]);
} else {
    $m = $found->first();
    $from = \Carbon\CarbonImmutable::parse($P['from'].' 00:00:00', 'Asia/Jakarta')->utc();
    $to = \Carbon\CarbonImmutable::parse($P['to'].' 00:00:00', 'Asia/Jakarta')->addDay()->utc();
    $rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');
    $wib = fn ($utc) => $utc ? \Carbon\CarbonImmutable::parse($utc, 'UTC')->setTimezone('Asia/Jakarta')->format('d/m H:i:s') : null;
    $median = function (array $values) { sort($values); return $values ? round($values[intdiv(count($values), 2)]) : null; };
    $all = fn () => DB::table('merchant_withdrawals')->where('merchant_id', $m->id);
    $period = fn () => $all()->where('gateway_created_at', '>=', $from)->where('gateway_created_at', '<', $to);

    $groups = [];
    $columns = ['amount', 'bank_code', 'bank_name', 'account_number', 'gateway_created_at', 'gateway_withdrawal_id', 'ref_id', 'gateway_payload'];
    foreach ($period()->where('status', 'FAILED')->orderBy('gateway_created_at')->select($columns)->cursor() as $row) {
        $key = $row->amount.'|'.$row->bank_code;
        $g = $groups[$key] ?? ['amount' => $row->amount, 'bank' => $row->bank_name ?: $row->bank_code, 'n' => 0, 'targets' => [], 'first' => $row->gateway_created_at, 'last' => null, 'gaps' => [], 'seconds' => [], 'ips' => [], 'sample' => null];
        $time = strtotime($row->gateway_created_at);
        if ($g['last'] && $time - strtotime($g['last']) < 600) $g['gaps'][] = $time - strtotime($g['last']);
        $payload = json_decode((string) $row->gateway_payload, true) ?: [];
        if (isset($payload['created_at'], $payload['updated_at']) && is_numeric($payload['updated_at'])) $g['seconds'][] = ($payload['updated_at'] - $payload['created_at']) / 1000;
        if (! empty($payload['ip_address'])) $g['ips'][$payload['ip_address']] = ($g['ips'][$payload['ip_address']] ?? 0) + 1;
        $g['n']++;
        $g['targets'][(string) $row->account_number] = true;
        $g['last'] = $row->gateway_created_at;
        $g['sample'] = ['id' => $row->gateway_withdrawal_id, 'ref' => $row->ref_id, 'waktu_wib' => $wib($row->gateway_created_at)];
        $groups[$key] = $g;
    }
    uasort($groups, fn ($a, $b) => $b['n'] <=> $a['n']);

    $failed = [];
    foreach (array_slice($groups, 0, 5) as $g) {
        arsort($g['ips']);
        $item = [
            'nominal' => $rp($g['amount']), 'bank' => $g['bank'], 'jumlah_gagal' => $g['n'], 'rekening_tujuan_berbeda' => count($g['targets']),
            'pertama_wib' => $wib($g['first']), 'terakhir_wib' => $wib($g['last']),
            'jeda_antar_percobaan_detik' => $median($g['gaps']), 'lama_sampai_gagal_detik' => $median($g['seconds']),
            'ip_pemohon' => array_slice($g['ips'], 0, 3, true), 'contoh' => $g['sample'],
            'berhasil_nominal_sama_ke_rekening_lain' => $period()->where('status', 'COMPLETED')->where('amount', $g['amount'])->whereNotIn('account_number', array_map('strval', array_keys($g['targets'])))->count(),
        ];
        if (count($g['targets']) === 1) {
            $history = $all()->where('status', 'COMPLETED')->where('account_number', (string) array_key_first($g['targets']))->selectRaw('count(*) n, min(amount) low, max(amount) high')->first();
            $item['riwayat_berhasil_ke_rekening_itu'] = $history->n ? ['jumlah' => (int) $history->n, 'terkecil' => $rp($history->low), 'terbesar' => $rp($history->high)] : 'belum pernah berhasil';
        }
        $failed[] = $item;
    }

    $say([
        'merchant' => $m->name, 'gateway' => $m->gateway, 'tipe' => $m->merchant_type, 'periode_wib' => $P['from'].' s/d '.$P['to'],
        'per_status' => $period()->selectRaw('status, count(*) n, sum(amount) a')->groupBy('status')->get()->map(fn ($r) => ['status' => $r->status, 'jumlah' => (int) $r->n, 'nominal' => $rp($r->a)]),
        'kelompok_gagal_terbesar' => $failed,
        'masih_pending' => $all()->where('status', 'PENDING')->orderBy('gateway_created_at')->limit(5)->get(['gateway_withdrawal_id', 'amount', 'bank_name', 'gateway_created_at'])
            ->map(fn ($r) => ['id' => $r->gateway_withdrawal_id, 'nominal' => $rp($r->amount), 'bank' => $r->bank_name, 'sejak_wib' => $wib($r->gateway_created_at)]),
        'cara_membaca' => 'Alasan gagal tidak disimpan, jadi penyebab hanya dugaan. Banyak gagal ke satu rekening dengan nominal sama, padahal rekening lain berhasil, mengarah ke rekening tujuan (misalnya limit akun). Gagal ke banyak rekening berbeda mengarah ke gateway, bank, atau saldo. Jeda yang rapat dan teratur berarti diulang otomatis.',
    ]);
}
