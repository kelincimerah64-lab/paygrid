<?php

namespace App\Http\Controllers;

use App\Models\BalanceReport;
use App\Models\BalanceReportLine;
use App\Services\Navigation\MenuBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** CS Pusat page "Laporan Saldo": the balance reports from the WhatsApp group, one row per report, one column per account. */
class BalanceReportController extends Controller
{
    public function index(Request $request): View
    {
        $zone = 'Asia/Jakarta';
        $date = rescue(fn () => CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('date'), $zone), null, false)
            ?: CarbonImmutable::now($zone)->startOfDay();

        $lines = BalanceReportLine::query()
            ->whereBetween('reported_at', [$date->setTimezone(config('app.timezone')), $date->addDay()->setTimezone(config('app.timezone'))])
            ->orderBy('reported_at')->orderBy('id')
            ->get();

        return view('paygrid.cs-pusat-saldo', [
            'roleLabel' => 'CS Pusat',
            'menus' => app(MenuBuilder::class)->centerSupport($request->user()),
            'active' => 'balance-report',
            'date' => $date->toDateString(),
            'accounts' => $lines->pluck('account')->unique()->values(),
            'reports' => $lines->groupBy('message_id'),
            'details' => BalanceReport::query()->whereIn('message_id', $lines->pluck('message_id')->unique())->get()->keyBy('message_id'),
        ]);
    }
}
