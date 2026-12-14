<?php

namespace App\Http\Controllers;

use App\Models\ChannelIncident;
use App\Services\AuditLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ChannelIncidentController extends Controller
{
    public function index(): View
    {
        $this->ensureAccess();

        $incidents = ChannelIncident::query()
            ->where('status', 'open')
            ->with('messages')
            ->orderByDesc('urgency_rank')
            ->orderByDesc('last_seen_at')
            ->paginate(config('paygrid.reports.default_page_size', 50));

        return view('paygrid.channel-incidents', ['incidents' => $incidents]);
    }

    public function resolve(ChannelIncident $incident, AuditLogService $audit): RedirectResponse
    {
        $this->ensureAccess();

        $before = $incident->only('status');
        $incident->update(['status' => 'resolved']);
        $audit->record('channel_incidents.resolved', $incident, $before, $incident->only('status'));

        return back()->with('status', 'Incident ditandai resolved.');
    }

    private function ensureAccess(): void
    {
        $user = auth()->user();
        $allowed = in_array($user?->role, ['superadmin', 'user_summary'], true)
            || in_array($user?->username, config('services.channel_incidents.allowed_usernames', []), true);

        abort_unless($allowed, 403);
    }
}
