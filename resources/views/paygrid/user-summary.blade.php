@extends('layouts.paygrid')

@section('content')
<div class="qris-hero">
    <div>
        <div class="eyebrow">User Summary</div>
        <h1>Tanya Isi Grup</h1>
    </div>
</div>

<style>
    .us-chat{display:flex;flex-direction:column;gap:12px;min-height:320px;max-height:60vh;overflow-y:auto;padding:4px 2px 12px}
    .us-msg{max-width:78%;padding:10px 14px;border-radius:14px;white-space:pre-wrap;line-height:1.5;word-break:break-word}
    .us-msg.me{align-self:flex-end;background:var(--primary,#2563eb);color:#fff}
    .us-msg.ai{align-self:flex-start;background:rgba(127,127,127,.14)}
    .us-msg.err{align-self:flex-start;background:rgba(220,38,38,.12);color:#b91c1c}
    .us-form{display:flex;gap:10px;align-items:flex-end;margin-top:8px}
    .us-form textarea{flex:1;resize:vertical;min-height:48px;max-height:160px;padding:10px 12px;border-radius:10px;border:1px solid rgba(127,127,127,.35);font:inherit;background:transparent;color:inherit}
    .us-hint{opacity:.7;font-size:13px;margin:0 0 10px}
    @media (max-width:700px){.us-msg{max-width:92%}}
</style>

<section class="card qris-panel section">
    <p class="us-hint">Tanya apa saja soal obrolan grup Telegram 7 hari terakhir, misalnya "apa topik pembicaraan grup HG CS X TECH SUPPORT?" atau "komplain apa yang paling sering muncul minggu ini?". Gambar belum dibaca. Jawaban datang dari AI internal, jadi cek sumber grup dan jam yang disebutkan.</p>
    <div id="us-chat" class="us-chat" aria-live="polite">
        <div class="us-msg ai">Halo, silakan tanya soal isi grup. Sebut nama grup lengkap kalau mau fokus ke satu grup.</div>
    </div>
    <form id="us-form" class="us-form">
        <textarea id="us-input" name="question" maxlength="1000" placeholder="Tulis pertanyaan…" required></textarea>
        <button id="us-send" class="btn primary" type="submit">Kirim</button>
    </form>
</section>

<script>
(() => {
    const chat = document.getElementById('us-chat');
    const form = document.getElementById('us-form');
    const input = document.getElementById('us-input');
    const send = document.getElementById('us-send');
    const history = [];

    const add = (kind, text) => {
        const el = document.createElement('div');
        el.className = 'us-msg ' + kind;
        el.textContent = text;
        chat.appendChild(el);
        chat.scrollTop = chat.scrollHeight;
        return el;
    };

    const ask = async () => {
        const question = input.value.trim();
        if (!question) return;
        add('me', question);
        input.value = '';
        send.disabled = true;
        const waiting = add('ai', 'Sedang membaca obrolan…');
        try {
            const response = await fetch(@json(route('user-summary.ask')), {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token())},
                body: JSON.stringify({question, history: history.slice(-12)}),
            });
            const body = await response.json().catch(() => ({}));
            waiting.remove();
            if (!response.ok) {
                add('err', body.error || (response.status === 422 ? 'Pertanyaan tidak valid.' : 'Gagal, coba lagi.'));
            } else {
                add('ai', body.answer);
                history.push({role: 'user', content: question}, {role: 'assistant', content: body.answer});
            }
        } catch (e) {
            waiting.remove();
            add('err', 'Koneksi terputus. Coba lagi.');
        } finally {
            send.disabled = false;
            input.focus();
        }
    };

    form.addEventListener('submit', (e) => { e.preventDefault(); ask(); });
    // Enter sends, Shift+Enter makes a new line.
    input.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(); } });
})();
</script>
@endsection
