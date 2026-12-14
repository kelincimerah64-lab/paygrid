<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Channel Incidents - PayGrid</title>
    <style>
        * { box-sizing:border-box; }
        body { margin:0; font-family:Arial, sans-serif; background:#f4f7fb; color:#071832; }
        .page { min-height:100vh; padding:24px; }
        .card { max-width:1100px; margin:0 auto; background:#fff; border:1px solid #dce5f2; border-radius:10px; padding:28px; box-shadow:0 8px 30px rgba(12,31,62,.08); }
        h1 { margin:0 0 4px; font-size:22px; }
        p.sub { color:#526174; margin:0 0 20px; }
        .status { color:#2e7d32; margin-bottom:12px; font-weight:600; }
        table { width:100%; border-collapse:collapse; font-size:13px; }
        th, td { text-align:left; padding:10px 8px; border-bottom:1px solid #eaf0f8; vertical-align:top; }
        th { color:#526174; font-size:11px; text-transform:uppercase; letter-spacing:.04em; }
        .badge { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:700; }
        .badge.low { background:#eef4fb; color:#1557c2; }
        .badge.medium { background:#fff3cd; color:#8a6500; }
        .badge.high { background:#ffe0cc; color:#b1500b; }
        .badge.critical { background:#fde0e0; color:#c62828; }
        .badge.channel { background:#eef4fb; color:#1557c2; margin-right:4px; }
        .snippets { margin:6px 0 0; padding-left:16px; color:#526174; }
        .snippets li { margin-bottom:4px; }
        .empty { color:#526174; padding:20px 0; }
        form.resolve button { border:0; border-radius:6px; padding:6px 12px; background:#1557c2; color:#fff; font-weight:700; font-size:12px; cursor:pointer; }
        .pagination { margin-top:16px; }
    </style>
</head>
<body>
<main class="page">
    <section class="card">
        <h1>Channel Incidents</h1>
        <p class="sub">Laporan dari Telegram & WhatsApp yang digabung otomatis jadi satu incident, diurut dari urgency tertinggi.</p>

        @if(session('status'))<div class="status">{{ session('status') }}</div>@endif

        @forelse($incidents as $incident)
            <table style="margin-bottom:12px">
                <tr>
                    <td style="width:60%">
                        <strong>{{ $incident->title }}</strong>
                        <div style="margin-top:4px">
                            <span class="badge {{ $incident->urgency }}">{{ strtoupper($incident->urgency) }}</span>
                            @foreach($incident->channels_seen as $channel)
                                <span class="badge channel">{{ ucfirst($channel) }}</span>
                            @endforeach
                        </div>
                        <ul class="snippets">
                            @foreach($incident->messages as $message)
                                <li>[{{ ucfirst($message->channel) }}] {{ $message->chat_title }} - {{ $message->snippet }}</li>
                            @endforeach
                        </ul>
                    </td>
                    <td>{{ $incident->last_seen_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</td>
                    <td>
                        <form class="resolve" method="post" action="{{ route('channel-incidents.resolve', $incident) }}">
                            @csrf
                            <button>Tandai Resolved</button>
                        </form>
                    </td>
                </tr>
            </table>
        @empty
            <div class="empty">Belum ada incident terbuka.</div>
        @endforelse

        <div class="pagination">{{ $incidents->links() }}</div>
    </section>
</main>
</body>
</html>
