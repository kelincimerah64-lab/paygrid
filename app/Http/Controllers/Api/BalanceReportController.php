<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BalanceReport;
use App\Models\BalanceReportLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Receives the "update saldo" reports Co PayGrid reads in the WhatsApp group. */
class BalanceReportController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $token = (string) config('services.saldo_reports.token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);

        $data = $request->validate([
            'message_id' => ['required', 'string', 'max:190'],
            'reported_at' => ['required', 'date'],
            'reporter_name' => ['nullable', 'string', 'max:255'],
            'reporter_phone' => ['nullable', 'string', 'max:30'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.account' => ['required', 'string', 'max:100'],
            'lines.*.amount' => ['required', 'integer'],
            'services' => ['nullable', 'array', 'max:50'],
            'services.*.name' => ['required', 'string', 'max:100'],
            'services.*.status' => ['required', 'string', 'max:100'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'pic' => ['nullable', 'string', 'max:255'],
        ]);

        // "16:20+07:00" is stored as the app's own time (UTC), or Eloquent would keep the 16:20 and drop the offset.
        $data['reported_at'] = CarbonImmutable::parse($data['reported_at'])->setTimezone(config('app.timezone'));

        // The same message sent twice (the bot retries) only updates its rows.
        foreach ($data['lines'] as $line) {
            BalanceReportLine::query()->updateOrCreate(
                ['message_id' => $data['message_id'], 'account' => $line['account']],
                ['amount' => $line['amount'], 'reported_at' => $data['reported_at'], 'reporter_name' => $data['reporter_name'] ?? null, 'reporter_phone' => $data['reporter_phone'] ?? null],
            );
        }

        BalanceReport::query()->updateOrCreate(
            ['message_id' => $data['message_id']],
            ['services' => $data['services'] ?? null, 'remarks' => $data['remarks'] ?? null, 'pic' => $data['pic'] ?? null],
        );

        return response()->json(['ok' => true, 'lines' => count($data['lines'])]);
    }
}
