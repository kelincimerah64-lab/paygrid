<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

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
}
