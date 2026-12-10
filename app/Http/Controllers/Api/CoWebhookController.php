<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WAHA's message events for the Co PayGrid session. WAHA runs on another host and cannot reach Co PayGrid, which only listens
 * on this machine, so the website checks the signature and passes the body on unchanged. Co PayGrid checks it again.
 */
class CoWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $key = (string) config('services.co_webhook.hmac_key');
        $signature = strtolower((string) $request->header('X-Webhook-Hmac'));
        abort_unless($key !== '' && hash_equals(hash_hmac('sha512', $request->getContent(), $key), $signature), 403);

        $this->keep($request->getContent());

        try {
            Http::withHeaders(['X-Webhook-Hmac' => $signature])
                ->withBody($request->getContent(), 'application/json')
                ->timeout(3)
                ->post((string) config('services.co_webhook.forward_to'))
                ->throw();
        } catch (\Throwable $exception) {
            // A 5xx makes WAHA try again later; Co PayGrid's own polling still sees the newest message meanwhile.
            report($exception);

            return response()->json(['ok' => false], 502);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * WAHA cannot list the messages of a chat (its history call fails), so the messages of the one group we talk in are kept
     * here as they arrive, one line each, to be read later. A failure here never stops the event reaching Co PayGrid.
     */
    private function keep(string $body): void
    {
        try {
            $message = json_decode($body, true)['payload'] ?? [];
            if (($message['from'] ?? null) !== config('services.co_webhook.keep_chat')) {
                return;
            }

            Log::build(['driver' => 'daily', 'path' => storage_path('logs/waha-group.log'), 'days' => 30])->info('message', [
                'at' => isset($message['timestamp']) ? date('Y-m-d H:i:s', (int) $message['timestamp'] + 7 * 3600).' WIB' : null,
                'from' => $message['_data']['notifyName'] ?? $message['participant'] ?? $message['from'],
                'me' => (bool) ($message['fromMe'] ?? false),
                'text' => $message['body'] ?? '',
                'media' => ($message['hasMedia'] ?? false) ? ($message['media']['url'] ?? true) : null,
            ]);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
