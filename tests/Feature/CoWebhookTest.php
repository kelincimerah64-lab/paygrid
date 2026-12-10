<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class CoWebhookTest extends TestCase
{
    use RefreshDatabase;
    use UsesBotTeleDatabase;

    private const BODY = '{"event":"message","session":"co-paygrid","payload":{"id":"x","from":"120@g.us","body":"update saldo"}}';

    private function send(string $signature)
    {
        return $this->call('POST', '/api/co-webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_HMAC' => $signature], self::BODY);
    }

    public function test_a_signed_event_is_passed_on_unchanged_to_co_paygrid(): void
    {
        config(['services.co_webhook.hmac_key' => 'k', 'services.co_webhook.forward_to' => 'http://127.0.0.1:8787/webhook']);
        Http::fake(['127.0.0.1:8787/*' => Http::response('ok')]);
        $signature = hash_hmac('sha512', self::BODY, 'k');

        $this->send($signature)->assertOk();

        Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:8787/webhook'
            && $request->body() === self::BODY
            && $request->header('X-Webhook-Hmac') === [$signature]);
    }

    public function test_the_messages_of_the_group_are_kept_and_others_are_not(): void
    {
        config(['services.co_webhook.hmac_key' => 'k', 'services.co_webhook.keep_chat' => '120@g.us']);
        Http::fake(['127.0.0.1:8787/*' => Http::response('ok')]);
        $file = storage_path('logs/waha-group-'.date('Y-m-d').'.log');
        @unlink($file);

        $other = '{"event":"message","payload":{"from":"999@g.us","body":"jangan simpan"}}';
        $this->call('POST', '/api/co-webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_HMAC' => hash_hmac('sha512', $other, 'k')], $other)->assertOk();
        $this->assertFileDoesNotExist($file);

        $this->send(hash_hmac('sha512', self::BODY, 'k'))->assertOk();
        $this->assertStringContainsString('update saldo', (string) file_get_contents($file));
        @unlink($file);
    }

    public function test_a_wrong_or_missing_signature_and_a_blank_key_pass_nothing_on(): void
    {
        Http::fake();
        config(['services.co_webhook.hmac_key' => 'k']);
        $this->send(hash_hmac('sha512', self::BODY, 'other'))->assertForbidden();
        $this->send('')->assertForbidden();

        config(['services.co_webhook.hmac_key' => '']);
        $this->send(hash_hmac('sha512', self::BODY, ''))->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_when_co_paygrid_is_down_waha_is_told_to_try_again(): void
    {
        config(['services.co_webhook.hmac_key' => 'k']);
        Http::fake(['127.0.0.1:8787/*' => Http::response('', 500)]);

        $this->send(hash_hmac('sha512', self::BODY, 'k'))->assertStatus(502);
    }
}
