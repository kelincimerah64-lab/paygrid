<?php

namespace App\Http\Controllers;

use App\Models\BalanceReport;
use App\Models\BotPersonnel;
use App\Models\BalanceReportLine;
use App\Services\Navigation\MenuBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** CS Pusat page "Laporan Saldo": the balance reports from the WhatsApp group, one row per report, one column per account. */
class BalanceReportController extends Controller
{
    /** account name as the CS writes it (lower case) => [short name, full name]. Other accounts show their own name in capitals. */
    private const ACCOUNT_HEADERS = [
        'nobu e-wallet' => ['E-Wallet', null],
        'nobu ovb (bi-fast & rtol)' => ['BI-Fast & RTOL', null],
        'durpay' => ['DurianPay', null],
        'magneto hg-amin' => ['MAGNETO', null],
        'tgp' => ['TGP', 'Trust GlobalPay'],
        // The grouped Inacash / Billway report; Koh Michael picked these short names.
        'kitatrust' => ['KT', 'Kitatrust'],
        'hg disburse' => ['HG DIS', 'HG Disburse'],
        'hg - artageto' => ['AG', 'Artageto'],
        'hg - magnetopay' => ['MAG', 'Magnetopay'],
        'hg- trustglobalpay' => ['TGP', 'Trust GlobalPay'],
        'hg - trustglobalpay' => ['TGP', 'Trust GlobalPay'],

    ];

    /** account name (lower case) => the heading its column sits under; accounts not listed have none and come last. */
    private const ACCOUNT_GROUPS = [
        'nobu e-wallet' => 'Inacash',
        'nobu ovb (bi-fast & rtol)' => 'Inacash',
        'kitatrust' => 'Inacash',
        'hg disburse' => 'Billway',
        'hg - artageto' => 'Billway',
        'hg - magnetopay' => 'Billway',
        'hg- trustglobalpay' => 'Billway',
        'hg - trustglobalpay' => 'Billway',
    ];

    // Names of the services as Koh Michael wants them shown; the stored text stays as the CS wrote it.
    private const SERVICE_LABELS = [
        'wd jalur ina' => 'WD INA',
        'wd jalur durpay' => 'WD DurianPay',
        'qris inacash' => 'QRIS INA',
        'qris billway' => 'QRIS BILL',
        'qris nobu' => 'QRIS NOBU',
        // The grouped report: the same service under Inacash and under Billway.
        'wd jalur nobu (inacash): bifast, rtol, ewallet' => 'WDN INA',
        'qris nobu (inacash)' => 'QRN INA',
        'wd jalur nobu (billway): bifast, rtol, ewallet' => 'WDN BILL',
        'qris nobu (billway)' => 'QRN BILL',
    ];

    public function index(Request $request): View
    {
        $zone = 'Asia/Jakarta';
        $date = rescue(fn () => CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('date'), $zone), null, false)
            ?: CarbonImmutable::now($zone)->startOfDay();

        $lines = BalanceReportLine::query()
            ->whereBetween('reported_at', [$date->setTimezone(config('app.timezone')), $date->addDay()->setTimezone(config('app.timezone'))])
            ->orderBy('reported_at')->orderBy('id')
            ->get();

        // Inacash columns, then Billway, then the rest; inside each the order of the day's first report.
        $group = fn (string $account): string => self::ACCOUNT_GROUPS[mb_strtolower($account)] ?? '';
        $accounts = $lines->pluck('account')->unique()
            ->sortBy(fn (string $account): int => ['Inacash' => 0, 'Billway' => 1, '' => 2][$group($account)])->values();
        // The heading over each run of columns: [label, how many columns].
        $groups = $accounts->reduce(function (array $runs, string $account) use ($group): array {
            $label = $group($account);
            if ($runs !== [] && end($runs)[0] === $label) {
                $runs[array_key_last($runs)][1]++;
            } else {
                $runs[] = [$label, 1];
            }

            return $runs;
        }, []);

        return view('paygrid.cs-pusat-saldo', [
            // Header of each account column, as Koh Michael wants it: the short name, and under it the full name.
            'headers' => $accounts->map(fn (string $account): array => self::ACCOUNT_HEADERS[mb_strtolower($account)] ?? [mb_strtoupper($account), null]),
            // The username is the callsign in the CS list, found by the reporter's number. Koh Michael: blank when it is not there, so the team sees the list is incomplete.
            'csNames' => BotPersonnel::query()->whereIn('phone', $lines->pluck('reporter_phone')->filter()->unique())->whereNotNull('callsign')->where('callsign', '!=', '')->pluck('callsign', 'phone'),
            'serviceLabels' => self::SERVICE_LABELS,
            'roleLabel' => 'CS Pusat',
            'menus' => app(MenuBuilder::class)->centerSupport($request->user()),
            'active' => 'balance-report',
            'date' => $date->toDateString(),
            // Koh Michael: service status, notes and PIC go in a second tab.
            'tab' => $request->query('tab') === 'status' ? 'status' : 'saldo',
            'accounts' => $accounts,
            'groups' => $groups,
            // Newest report first (Koh Michael); the account columns keep the order of the day's first report.
            'reports' => $lines->groupBy('message_id')->reverse(),
            'details' => BalanceReport::query()->whereIn('message_id', $lines->pluck('message_id')->unique())->get()->keyBy('message_id'),
        ]);
    }
}
