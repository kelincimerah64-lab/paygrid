// Run by transaction.ts through "php artisan tinker". $P holds one transaction id or reference.
// Read-only. Only the listed columns leave the server: no customers, bank accounts, tokens or payment links.
try { DB::statement('SET SESSION max_statement_time = 25'); } catch (\Throwable $e) {}
$id = $P['id'];
$prefix = addcslashes($id, '%_\\').'%';
$rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');
$wib = fn ($utc) => $utc ? \Carbon\CarbonImmutable::parse($utc, 'UTC')->setTimezone('Asia/Jakarta')->format('d/m/Y H:i:s') : null;
$names = DB::table('merchants')->pluck('name', 'id');

$topupColumns = ['id', 'merchant_id', 'gateway', 'channel', 'status', 'gateway_status', 'amount', 'fee_amount', 'net_amount', 'gateway_ref_id', 'rrn',
    'submitted_at', 'succeeded_at', 'callback_received_at', 'expires_at', 'is_processed', 'processed_at', 'checked_by_role'];
// One query per column, so each uses its own index.
$topups = collect();
foreach (['gateway_ref_id' => $prefix, 'payment_id' => $id, 'transaction_id' => $id, 'rrn' => $id] as $column => $value) {
    if ($topups->isNotEmpty()) break;
    $topups = DB::table('topup_requests')->where($column, $column === 'gateway_ref_id' ? 'like' : '=', $value)->limit(5)->get($topupColumns);
}

$withdrawalColumns = ['merchant_id', 'gateway', 'status', 'amount', 'net_amount', 'fee', 'bank_name', 'gateway_withdrawal_id', 'ref_id', 'gateway_created_at', 'gateway_completed_at', 'synced_at', 'gateway_payload'];
$withdrawals = collect();
foreach (['gateway_withdrawal_id', 'ref_id'] as $column) {
    if ($withdrawals->isNotEmpty()) break;
    $withdrawals = DB::table('merchant_withdrawals')->where($column, 'like', $prefix)->limit(5)->get($withdrawalColumns);
}

$found = $topups->map(fn ($t) => [
    'jenis' => 'top-up', 'merchant' => $names[$t->merchant_id] ?? '?', 'gateway' => $t->gateway, 'channel' => $t->channel,
    'status' => $t->status, 'status_gateway' => $t->gateway_status, 'nominal' => $rp($t->amount), 'fee' => $rp($t->fee_amount), 'bersih' => $rp($t->net_amount),
    'id_gateway' => $t->gateway_ref_id, 'rrn' => $t->rrn,
    'dibuat_wib' => $wib($t->submitted_at), 'sukses_wib' => $wib($t->succeeded_at), 'callback_wib' => $wib($t->callback_received_at), 'kedaluwarsa_wib' => $wib($t->expires_at),
    'sudah_diproses_cs' => (bool) $t->is_processed, 'diproses_wib' => $wib($t->processed_at), 'diproses_oleh_peran' => $t->checked_by_role,
])->concat($withdrawals->map(function ($w) use ($names, $rp, $wib) {
    $payload = json_decode((string) $w->gateway_payload, true) ?: [];
    return [
        'jenis' => 'withdrawal', 'merchant' => $names[$w->merchant_id] ?? '?', 'gateway' => $w->gateway, 'status' => $w->status,
        'nominal' => $rp($w->amount), 'fee' => $rp($w->fee), 'total_dipotong' => $rp($w->net_amount), 'bank' => $w->bank_name,
        'id_gateway' => $w->gateway_withdrawal_id, 'ref' => $w->ref_id,
        'dibuat_wib' => $wib($w->gateway_created_at), 'selesai_wib' => $wib($w->gateway_completed_at), 'sinkron_terakhir_wib' => $wib($w->synced_at),
        'ip_pemohon' => $payload['ip_address'] ?? null,
    ];
}));

echo PHP_EOL, 'REPORT:', json_encode([
    'ditemukan' => $found->count(),
    'transaksi' => $found->values(),
    'cara_membaca' => 'Alasan gagal tidak disimpan. Kosong berarti ID itu tidak ada di PayGrid.',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
