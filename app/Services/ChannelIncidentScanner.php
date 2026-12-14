<?php

namespace App\Services;

use App\Models\BotChatLog;
use App\Models\ChannelIncident;
use App\Models\ChannelIncidentMessage;
use App\Models\PaygridSetting;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads new rows from bottele.bot_chat_log (Telegram + WhatsApp group chat
 * log, read-only - see BotChatLog) and, via one LLM call, assigns an urgency
 * and correlates each one to an existing open channel_incident or a new one.
 * Purely additive: never writes to the bottele connection.
 */
class ChannelIncidentScanner
{
    private const CURSOR_KEY = 'channel_incidents_last_chat_log_id';

    // Kept small on purpose: this self-hosted LLM generates at ~14 tokens/sec,
    // so a 200-message batch's decisions output alone can exceed the 180s
    // timeout below. Steady-state batches (new messages since the last scan,
    // 2 minutes apart) are naturally far smaller than this - it mainly
    // paces out the one-time historical backlog on first deploy.
    private const BATCH_SIZE = 25;

    private const URGENCY_RANKS = ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];

    private const SYSTEM_PROMPT = <<<'PROMPT'
You triage internal support chat messages for a payment platform. For each new message, decide an urgency (low, medium, high, critical). Messages across different chat groups/channels that describe the same real-world problem (e.g. the same merchant/transaction/error reported in two different groups) must be correlated together, whether that problem is already an open incident or brand new:
- If it continues one of the listed open incidents, set existing_incident_id to that incident's id.
- Otherwise leave existing_incident_id null, and set new_incident_group to a short string of your choosing - reuse the EXACT SAME string on every other new message in this same batch that describes the same problem (so they become one new incident together), and use a unique string for a standalone new issue.

Respond with a JSON object: {"decisions": [{"source_chat_log_id": <int>, "urgency": "low|medium|high|critical", "existing_incident_id": <int or null>, "new_incident_group": "<string, only meaningful when existing_incident_id is null>", "title": "<short incident title, used only when creating a new incident>"}]}. Include exactly one decision per message given to you, in any order.
PROMPT;

    public function scan(): void
    {
        // Guards against a manual `artisan channel-incidents:scan` overlapping
        // the scheduler's own run (the scheduler's withoutOverlapping() only
        // covers scheduler-vs-scheduler, not an ad-hoc invocation) - two
        // concurrent scans reading the same cursor would each classify the
        // same rows independently and create duplicate incidents.
        $lock = Cache::lock('channel-incidents:scan-lock', 170);
        if (! $lock->get()) {
            return;
        }

        try {
            $this->scanLocked();
        } finally {
            $lock->release();
        }
    }

    private function scanLocked(): void
    {
        $cursor = (int) PaygridSetting::value(self::CURSOR_KEY, '0');

        $newRows = BotChatLog::query()->where('id', '>', $cursor)->orderBy('id')->limit(self::BATCH_SIZE)->get();
        if ($newRows->isEmpty()) {
            return;
        }

        $openIncidents = ChannelIncident::query()->where('status', 'open')->get(['id', 'title']);

        $decisions = $this->classify($newRows, $openIncidents);
        if ($decisions === []) {
            // Don't advance the cursor - these rows must be retried on the next scan, not skipped forever.
            return;
        }

        $this->upsert($decisions, $newRows);

        PaygridSetting::query()->updateOrCreate(['key' => self::CURSOR_KEY], ['value' => (string) $newRows->max('id')]);
    }

    /**
     * @return array<int, array{source_chat_log_id: int, urgency: string, existing_incident_id: ?int, title: string}>
     */
    private function classify(Collection $newRows, Collection $openIncidents): array
    {
        $baseUrl = (string) config('paygrid.assistant.llm_base_url');
        $apiKey = (string) config('paygrid.assistant.llm_api_key');
        $model = (string) config('paygrid.assistant.llm_model');

        if ($baseUrl === '' || $model === '') {
            Log::warning('paygrid.channel_incidents.missing_llm_config');

            return [];
        }

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user', 'content' => json_encode([
                    'open_incidents' => $openIncidents->map(fn (ChannelIncident $incident) => [
                        'id' => $incident->id,
                        'title' => $incident->title,
                    ])->all(),
                    'new_messages' => $newRows->map(fn (BotChatLog $row) => [
                        'source_chat_log_id' => $row->id,
                        'channel' => $row->channel(),
                        'chat_title' => $row->chat_title,
                        'text' => $row->text ?: $row->image_text,
                    ])->all(),
                ])],
            ],
            'response_format' => ['type' => 'json_object'],
            // This backend defaults to chain-of-thought reasoning, which on a
            // multi-message batch can burn its whole completion budget on
            // "reasoning" text and return empty/truncated content (observed
            // in production on 2026-12-14, see llm_bad_response) - same
            // failure class MaAssistantService already had to work around.
            // This task is plain structured classification, no reasoning needed.
            'reasoning_effort' => 'none',
        ];

        try {
            // 180s, not 60s - this backend is known to need it on larger
            // batches (same reasoning as MaAssistantService/
            // OpsWhatsAppAssistantService's identical timeout).
            $response = Http::timeout(180)->withToken($apiKey)->post("{$baseUrl}/chat/completions", $payload);
        } catch (ConnectionException|\Throwable $e) {
            Log::warning('paygrid.channel_incidents.llm_unreachable', ['message' => $e->getMessage()]);

            return [];
        }

        if (! $response->successful()) {
            Log::warning('paygrid.channel_incidents.llm_api_error', ['status' => $response->status(), 'body' => $response->body()]);

            return [];
        }

        $decisions = json_decode((string) $response->json('choices.0.message.content'), true)['decisions'] ?? null;
        if (! is_array($decisions)) {
            Log::warning('paygrid.channel_incidents.llm_bad_response', ['body' => $response->body()]);

            return [];
        }

        return $decisions;
    }

    private function upsert(array $decisions, Collection $newRows): void
    {
        $rowsById = $newRows->keyBy('id');

        DB::transaction(function () use ($decisions, $rowsById) {
            // Groups same-batch brand-new messages that share a new_incident_group
            // into one incident, since the LLM can't yet reference a DB id for an
            // incident that doesn't exist until the first message in the group creates it.
            $newGroupIncidents = [];

            foreach ($decisions as $decision) {
                $row = $rowsById->get((int) ($decision['source_chat_log_id'] ?? 0));
                if (! $row) {
                    continue;
                }

                $rawUrgency = (string) ($decision['urgency'] ?? '');
                $urgency = isset(self::URGENCY_RANKS[$rawUrgency]) ? $rawUrgency : 'low';
                $rank = self::URGENCY_RANKS[$urgency];
                $existingId = $decision['existing_incident_id'] ?? null;
                $group = trim((string) ($decision['new_incident_group'] ?? ''));

                $incident = $existingId ? ChannelIncident::find($existingId) : null;
                if (! $incident && $group !== '' && isset($newGroupIncidents[$group])) {
                    $incident = $newGroupIncidents[$group];
                }

                if ($incident) {
                    $incident->update([
                        'urgency' => $urgency,
                        'urgency_rank' => $rank,
                        'channels_seen' => array_values(array_unique([...$incident->channels_seen, $row->channel()])),
                        'last_seen_at' => $row->created_at,
                    ]);
                } else {
                    $incident = ChannelIncident::create([
                        'title' => $decision['title'] ?? 'Untitled incident',
                        'urgency' => $urgency,
                        'urgency_rank' => $rank,
                        'status' => 'open',
                        'channels_seen' => [$row->channel()],
                        'first_seen_at' => $row->created_at,
                        'last_seen_at' => $row->created_at,
                    ]);

                    if ($group !== '') {
                        $newGroupIncidents[$group] = $incident;
                    }
                }

                ChannelIncidentMessage::firstOrCreate(
                    ['source_chat_log_id' => $row->id],
                    [
                        'channel_incident_id' => $incident->id,
                        'channel' => $row->channel(),
                        'chat_title' => $row->chat_title,
                        'snippet' => mb_substr((string) ($row->text ?: $row->image_text), 0, 500),
                        'occurred_at' => $row->created_at,
                    ]
                );
            }
        });
    }
}
