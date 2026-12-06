// Run by top-agents.ts through "php artisan tinker". $P holds from and to (WIB dates).
// Read-only. Successful top-ups added up per agent (all merchants of the agent together); only agent names and totals leave the server.
// Demo stores (slug ending in -demo) are not counted.
$from = \Carbon\CarbonImmutable::parse($P['from'].' 00:00:00', 'Asia/Jakarta')->utc();
$to = \Carbon\CarbonImmutable::parse($P['to'].' 00:00:00', 'Asia/Jakarta')->addDay()->utc();
try { DB::statement('SET SESSION max_statement_time = 25'); } catch (\Throwable $e) {}
$rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');

$perAgent = DB::table('topup_requests')
    ->join('merchants', 'merchants.id', '=', 'topup_requests.merchant_id')
    ->where('merchants.slug', 'not like', '%-demo')
    ->where('topup_requests.status', 'success')
    ->where('topup_requests.submitted_at', '>=', $from)->where('topup_requests.submitted_at', '<', $to)
    ->selectRaw('merchants.agent_id a, count(*) n, sum(topup_requests.amount) amt, count(distinct topup_requests.merchant_id) m')
    ->groupBy('merchants.agent_id')->get();
$agents = DB::table('agents')->whereIn('id', $perAgent->pluck('a'))->get(['id', 'code', 'name'])->keyBy('id');

$rows = $perAgent->map(fn ($r) => [
    'agen' => $agents->get($r->a)?->name ?? 'tanpa agen',
    'kode' => $agents->get($r->a)?->code ?? '-',
    'merchant' => (int) $r->m,
    'jumlah' => (int) $r->n,
    'nominal' => (float) $r->amt,
]);
$show = fn ($r) => ['agen' => $r['agen'], 'kode' => $r['kode'], 'merchant' => $r['merchant'], 'jumlah' => $r['jumlah'], 'nominal' => $rp($r['nominal'])];

$out = [
    'periode_wib' => $P['from'].' s/d '.$P['to'],
    'agen_urut_nominal' => $rows->sortByDesc('nominal')->take(10)->values()->map($show),
    'agen_urut_jumlah' => $rows->sortByDesc('jumlah')->take(10)->values()->map($show),
];

echo PHP_EOL, 'REPORT:', json_encode($out, JSON_UNESCAPED_UNICODE), PHP_EOL;
