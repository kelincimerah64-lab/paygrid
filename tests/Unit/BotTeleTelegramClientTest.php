<?php

namespace Tests\Unit;

use App\Services\BotTele\TelegramClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BotTeleTelegramClientTest extends TestCase
{
    public function test_a_short_rate_limit_is_waited_out_and_retried_once(): void
    {
        config(['bottele.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 1', 'parameters' => ['retry_after' => 1]], 429)
            ->push(['ok' => true, 'result' => ['message_id' => 55]])]);

        $this->assertSame(55, app(TelegramClient::class)->sendMessage(-100, 'hi'));
        Http::assertSentCount(2);
    }

    public function test_a_long_rate_limit_is_not_waited_for(): void
    {
        config(['bottele.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 30]], 429)]);

        $this->assertNull(app(TelegramClient::class)->sendMessage(-100, 'hi'));
        Http::assertSentCount(1);
    }
}
