// Run by report.ts through "php artisan tinker". $P holds from, to (WIB dates) and an optional merchant name or agent name.
// Read-only. Only totals and merchant names leave the server: no customers, contacts, accounts or keys.
// Demo stores (slug ending in -demo) are not counted.
$from = \Carbon\CarbonImmutable::parse($P['from'].' 00:00:00', 'Asia/Jakarta')->utc();
$to = \Carbon\CarbonImmutable::parse($P['to'].' 00:00:00', 'Asia/Jakarta')->addDay()->utc();
try { DB::statement('SET SESSION max_statement_time = 25'); } catch (\Throwable $e) {}
$rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');

$merchants = DB::table('merchants')->where('slug', 'not like', '%-demo');
if ($P['merchant'] !== '') {
    $merchants->where('name', 'like', '%'.addcslashes($P['merchant'], '%_\\').'%');
}
// "Agen EPC": the merchants of the agents whose name or code contains the text. Only id, code and name of the agent are read.
$agentName = $P['agent'] ?? '';
$agents = collect();
if ($agentName !== '') {
    $like = '%'.addcslashes($agentName, '%_\\').'%';
    $agents = DB::table('agents')->where('name', 'like', $like)->orWhere('code', 'like', $like)->limit(10)->get(['id', 'code', 'name']);
    $merchants->whereIn('agent_id', $agents->pluck('id'));
}
$ids = (clone $merchants)->pluck('id');
$period = fn (string $table, string $column) => DB::table($table)->whereIn('merchant_id', $ids)->where($column, '>=', $from)->where($column, '<', $to);

$out = [
    'periode_wib' => $P['from'].' s/d '.$P['to'],
    'catatan' => 'Toko demo tidak dihitung.',
    'merchant' => [
        'jumlah' => $ids->count(),
        'per_tipe' => (clone $merchants)->selectRaw('merchant_type t, count(*) n')->groupBy('t')->pluck('n', 't'),
        'aktif' => (clone $merchants)->where('is_active', true)->count(),
        'topup_menyala' => (clone $merchants)->where('topup_enabled', true)->count(),
    ],
    'topup_per_status' => $period('topup_requests', 'submitted_at')
        ->selectRaw('status, count(*) n, sum(amount) a, sum(fee_amount) f, sum(net_amount) net')->groupBy('status')->get()
        ->map(fn ($r) => ['status' => $r->status, 'jumlah' => (int) $r->n, 'nominal' => $rp($r->a), 'fee' => $rp($r->f), 'bersih' => $rp($r->net)]),
    'topup_sukses_per_gateway' => $period('topup_requests', 'submitted_at')->where('status', 'success')
        ->selectRaw('gateway, count(*) n, sum(amount) a')->groupBy('gateway')->get()
        ->map(fn ($r) => ['gateway' => $r->gateway, 'jumlah' => (int) $r->n, 'nominal' => $rp($r->a)]),
    // Computed here so the model never has to add numbers up: fee kept from successful top-ups, and from completed withdrawals.
    'total_fee' => [
        'topup_sukses' => $rp($period('topup_requests', 'submitted_at')->where('status', 'success')->sum('fee_amount')),
        'withdrawal_selesai' => $rp($period('merchant_withdrawals', 'gateway_created_at')->where('status', 'COMPLETED')->sum('fee')),
    ],
    'withdrawal_per_status' => $period('merchant_withdrawals', 'gateway_created_at')
        ->selectRaw('status, count(*) n, sum(amount) a')->groupBy('status')->get()
        ->map(fn ($r) => ['status' => $r->status, 'jumlah' => (int) $r->n, 'nominal' => $rp($r->a)]),
    'tiket_support_per_status' => $period('support_tickets', 'created_at')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status'),
    'saldo_gateway_terakhir' => DB::table('merchant_gateway_balances')->whereIn('merchant_id', $ids)
        ->selectRaw('gateway, sum(active_balance) a, sum(pending_balance) p, max(synced_at) s')->groupBy('gateway')->get()
        ->map(fn ($r) => ['gateway' => $r->gateway, 'aktif' => $rp($r->a), 'pending' => $rp($r->p), 'sinkron_utc' => $r->s]),
];

$top = $period('topup_requests', 'submitted_at')->where('status', 'success')
    ->selectRaw('merchant_id m, count(*) n, sum(amount) a')->groupBy('m')->orderByDesc('a')->limit(10)->get();
$many = $period('topup_requests', 'submitted_at')->where('status', 'success')
    ->selectRaw('merchant_id m, count(*) n, sum(amount) a')->groupBy('m')->orderByDesc('n')->limit(10)->get();
$filtered = $P['merchant'] !== '' || $agentName !== '';
// With a merchant or agent filter: where the fee comes from, merchant by merchant.
$fees = $filtered
    ? $period('topup_requests', 'submitted_at')->where('status', 'success')->selectRaw('merchant_id m, sum(fee_amount) f')->groupBy('m')->orderByDesc('f')->limit(10)->get()
    : collect();
$names = DB::table('merchants')->whereIn('id', $top->pluck('m')->merge($many->pluck('m'))->merge($fees->pluck('m')))->pluck('name', 'id');
$row = fn ($r) => ['merchant' => $names[$r->m] ?? '?', 'jumlah' => (int) $r->n, 'nominal' => $rp($r->a)];
$out['merchant_volume_tertinggi'] = $top->map($row);
$out['merchant_transaksi_terbanyak'] = $many->map($row);
if ($filtered) {
    $out['fee_topup_sukses_per_merchant'] = $fees->map(fn ($r) => ['merchant' => $names[$r->m] ?? '?', 'fee' => $rp($r->f)]);
}
if ($agentName !== '') {
    $out['agen_cocok'] = $agents->map(fn ($a) => ['kode' => $a->code, 'nama' => $a->name]);
}

if ($P['merchant'] !== '') {
    $out['merchant_cocok'] = (clone $merchants)->orderBy('name')->limit(10)->get(['name', 'merchant_type', 'gateway', 'is_active', 'topup_enabled']);
} else {
    $out['agent_aktif'] = DB::table('agents')->where('is_active', true)->count();
    $out['user_per_role'] = DB::table('users')->where('is_demo', false)->selectRaw('role, count(*) n')->groupBy('role')->pluck('n', 'role');
}

echo PHP_EOL, 'REPORT:', json_encode($out, JSON_UNESCAPED_UNICODE), PHP_EOL;
