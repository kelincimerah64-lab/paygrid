<?php

namespace App\Services\Navigation;

use App\Models\Merchant;
use App\Models\MerchantTicket;
use App\Models\SupportTicket;
use Illuminate\Support\Facades\Cache;

class MenuBuilder
{
    public function admin(): array
    {
        return [
            ['key' => 'users', 'label' => 'Data User', 'url' => route('admin.users')],
            ['key' => 'logs', 'label' => 'Log Aktivitas', 'url' => route('admin.logs')],
            ['key' => 'monitoring', 'label' => 'Monitoring Gateway', 'url' => route('admin.monitoring')],
            ['key' => 'topup', 'label' => 'Top Up Request', 'url' => route('admin.users')],
            ['key' => 'checklist', 'label' => 'Sukses Checklist', 'url' => route('admin.users')],
            ['key' => 'finance', 'label' => 'Toko Finance', 'url' => route('admin.users')],
            ['key' => 'cs', 'label' => 'Toko CS', 'url' => route('admin.users')],
        ];
    }

    public function ma(): array
    {
        $summary = \App\Http\Controllers\UserSummaryController::allows(request()->user())
            ? [['key' => 'summary', 'label' => 'Tanya Isi Grup', 'url' => route('user-summary.index')]]
            : [];

        return [...$summary,
            ['key' => 'overview', 'label' => 'Overview', 'url' => route('ma.overview')],
            ['key' => 'report', 'label' => 'Report', 'url' => route('ma.report')],
            ['key' => 'fee', 'label' => 'Fee', 'url' => route('ma.fee')],
            ['key' => 'approval', 'label' => 'Request Approval', 'url' => route('ma.approvals')],
            ['key' => 'mapping', 'label' => 'Mapping Agen', 'url' => route('ma.mapping')],
            ['key' => 'insentif', 'label' => 'Form Insentif', 'url' => route('ma.insentif')],
            ['key' => 'stores', 'label' => 'List Toko', 'url' => route('ma.stores')],
            ['key' => 'agents', 'label' => 'Agen', 'url' => route('ma.agents')],
            ['key' => 'create-store', 'label' => 'Create Toko', 'url' => route('ma.create-store')],
            ['key' => 'bot-monitoring', 'label' => 'Monitoring Bot Telegram', 'url' => route('ma.bot-monitoring')],
            ['key' => 'analytics', 'label' => 'Analytics', 'url' => route('ma.analytics')],
            ['key' => 'monitor', 'label' => 'Monitor CS', 'url' => route('cs-scope.index')],
            ['key' => 'create-ticket', 'label' => 'Create Ticket', 'url' => route('ma.tickets.index')],
            ['key' => 'wa-tickets', 'label' => 'Tiket WA (Uji Coba)', 'url' => route('ma.wa-tickets.index')],
        ];
    }

    public function agent(): array
    {
        return [
            ['key' => 'overview', 'label' => 'Overview', 'url' => route('agent.overview')],
            ['key' => 'fee', 'label' => 'Fee', 'url' => route('agent.fee')],
            ['key' => 'insentif', 'label' => 'Form Insentif', 'url' => route('agent.insentif')],
            ['key' => 'create-store', 'label' => 'Create Toko', 'url' => route('agent.create-store')],
            ['key' => 'status-request', 'label' => 'Status Request', 'url' => route('agent.requests')],
            ['key' => 'monitor', 'label' => 'Monitor CS', 'url' => route('cs-scope.index')],
            ['key' => 'create-ticket', 'label' => 'Create Ticket', 'url' => route('ma.tickets.index')],
        ];
    }

    public function csScope(): array
    {
        return [
            ['key' => 'monitor', 'label' => 'Monitor', 'url' => route('cs-scope.index')],
        ];
    }

    public function userSummary(): array
    {
        return [
            ['key' => 'summary', 'label' => 'User Summary', 'url' => route('user-summary.index')],
        ];
    }

    public function csMonitor(): array
    {
        return [
            ['key' => 'cs-monitor', 'label' => 'Monitor CS Absen', 'url' => route('cs-monitor.index')],
            ['key' => 'cs-monitor-users', 'label' => 'List User', 'url' => route('cs-monitor.users')],
        ];
    }

    public function centerSupport(): array
    {
        // This menu is rebuilt on every CS Pusat page nav (it's the sidebar),
        // so these 3 badge counts would otherwise re-run on every click -
        // cached briefly so a burst of navigation shares one count.
        [$pendingAuto, $openManual, $openSupport] = Cache::remember('center-support:sidebar-badges', 10, fn () => [
            SupportTicket::query()->whereNotNull('submitted_to_center_at')->whereNull('center_updated_at')->count(),
            MerchantTicket::query()->where('department', '!=', 'general')->whereIn('status', ['open', 'in_progress'])->count(),
            MerchantTicket::query()->where('department', 'general')->whereIn('status', ['open', 'in_progress'])->count(),
        ]);

        $menu = [
            ['key' => 'tickets', 'label' => 'Tickets', 'url' => route('center-support.tickets'), 'badge' => $pendingAuto ?: null],
            ['key' => 'manual-tickets', 'label' => 'Manual Tickets', 'url' => route('dept-tickets.index'), 'badge' => $openManual ?: null],
            ['key' => 'merchant-support', 'label' => 'Tiket Toko', 'url' => route('dept-tickets.index', ['department' => 'general']), 'badge' => $openSupport ?: null],
            ['key' => 'bot-monitoring', 'label' => 'Monitoring Bot Telegram', 'url' => route('center-support.bot-monitoring')],
        ];

        // MA/superadmin also open CS Pusat pages, but broadcast is CS Pusat only.
        if (auth()->user()?->role === 'cs_pusat') {
            $menu[] = ['key' => 'broadcast-telegram', 'label' => 'Broadcast Telegram', 'url' => route('center-support.broadcast')];
            $menu[] = ['key' => 'bot-directory', 'label' => 'Daftar Bot Telegram', 'url' => route('center-support.bot-directory')];
            $menu[] = ['key' => 'balance-report', 'label' => 'Laporan Saldo', 'url' => route('center-support.balance-report')];
            $menu[] = ['key' => 'personnel', 'label' => 'CS & Tech Support', 'url' => route('center-support.personnel')];
        }

        return $menu;
    }

    public function merchantCs(Merchant $merchant): array
    {
        if ($merchant->isScript()) {
            $menu = [
                ['key' => 'tickets', 'label' => 'Tiket status', 'url' => route('merchant.cs.tickets', $merchant)],
                ['key' => 'history', 'label' => 'History TRX', 'url' => route('merchant.cs.history', $merchant)],
            ];
        } else {
            $menu = [
                ['key' => 'tickets', 'label' => 'Tickets', 'url' => route('merchant.cs.tickets', $merchant)],
                ['key' => 'topup', 'label' => 'Topup Request', 'url' => route('merchant.cs.topup', $merchant)],
                ['key' => 'checklist', 'label' => 'Sukses Checklist', 'url' => route('merchant.cs.checklist', $merchant)],
            ];
        }

        if ($merchant->general_ticket_enabled) {
            $menu[] = ['key' => 'support-ticket', 'label' => 'Create Ticket', 'url' => route('merchant.tickets.simple.create', $merchant)];
        }

        return $menu;
    }

    public function merchantFinance(Merchant $merchant): array
    {
        return [
            ['key' => 'overview', 'label' => 'Overview', 'url' => route('merchant.finance.overview', $merchant)],
            ['key' => 'settlement', 'label' => 'Settlement', 'url' => route('merchant.finance.settlement', $merchant)],
            ['key' => 'report', 'label' => 'Report', 'url' => route('merchant.finance.report', $merchant)],
        ];
    }

    public function merchantAdmin(Merchant $merchant): array
    {
        $menu = [
            ['key' => 'users', 'label' => 'Data User', 'url' => route('merchant.admin.users', $merchant)],
            ['key' => 'settings', 'label' => 'Atur Minimum Topup', 'url' => route('merchant.admin.settings', $merchant)],
            ['key' => 'logs', 'label' => 'Log Aktivitas', 'url' => route('merchant.admin.logs', $merchant)],
        ];

        if ($merchant->isCm()) {
            $menu[] = ['key' => 'qris', 'label' => 'Topup Request', 'url' => route('merchant.admin.qris', $merchant)];
            $menu[] = ['key' => 'checklist', 'label' => 'Sukses Checklist', 'url' => route('merchant.admin.checklist', $merchant)];
        } else {
            $menu[] = ['key' => 'history', 'label' => 'History TRX', 'url' => route('merchant.admin.history', $merchant)];
        }

        $menu[] = ['key' => 'finance', 'label' => 'Toko Finance', 'url' => route('merchant.finance.overview', $merchant)];
        $menu[] = ['key' => 'cs', 'label' => 'Toko CS', 'url' => route('merchant.cs.tickets', $merchant)];

        if ($merchant->general_ticket_enabled) {
            $menu[] = ['key' => 'support-ticket', 'label' => 'Create Ticket', 'url' => route('merchant.tickets.simple.create', $merchant)];
        }

        return $menu;
    }
}
