<?php

namespace Tests\Feature;

use App\Models\BotTicket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class BotTeleHealthCheckTest extends TestCase
{
    use UsesBotTeleDatabase;

    private const REPORT_CHAT = '555000111';

    private string $logPath;

    private ?string $originalLog = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['bottele.health_report_chat_id' => self::REPORT_CHAT, 'app.timezone' => 'UTC']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        // 14:00 WIB = 07:00 UTC; the check looks back to 13:00 WIB.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-03 14:00:00', 'Asia/Jakarta'));

        $this->logPath = storage_path('logs/laravel.log');
        $this->originalLog = is_file($this->logPath) ? file_get_contents($this->logPath) : null;
        // The real local log may hold bot lines from the same clock hour.
        file_put_contents($this->logPath, '');
    }

    protected function tearDown(): void
    {
        $this->originalLog === null ? @unlink($this->logPath) : file_put_contents($this->logPath, $this->originalLog);

        parent::tearDown();
    }

    private function ticket(string $id, array $attributes): void
    {
        BotTicket::query()->create(['ticket_id' => $id, 'created_at' => '2026-11-03 13:30:00', 'status' => 'OPEN', ...$attributes]);
    }

    public function test_quiet_hour_sends_nothing(): void
    {
        $this->ticket('HGT-OK', ['status' => 'RESOLVED', 'completed_at' => '2026-11-03 13:40:00']);
        // Expired before the window: already reported by the previous run.
        $this->ticket('HGT-OLD-EXPIRY', ['status' => 'EXPIRED', 'completed_at' => '2026-11-03 12:59:59']);

        $this->artisan('bottele:health-check')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_problems_of_the_last_hour_are_reported_once_to_the_report_chat(): void
    {
        config(['bottele.automation_since' => '2026-10-28 08:20:28']);
        $this->ticket('HGT-EXP', ['status' => 'EXPIRED', 'completed_at' => '2026-11-03 13:20:00']);
        $this->ticket('HGT-ESC', ['status' => 'ASSIGNED', 'escalated' => true, 'escalated_at' => '2026-11-03 13:10:00', 'assigned_name' => 'drayy']);
        $this->ticket('HGT-WAIT', ['created_at' => '2026-11-03 12:30:00']);
        // Waiting for more than two hours: reported by an earlier run already.
        $this->ticket('HGT-WAIT-OLD', ['created_at' => '2026-11-03 11:00:00']);
        $this->ticket('HGT-20261024', ['created_at' => '2026-10-24 17:03:36', 'status' => 'EXPIRED', 'updated_at' => '2026-11-03 13:05:00']);

        file_put_contents($this->logPath, implode("\n", [
            '[2026-11-03 05:59:59] production.ERROR: bottele.telegram_call_failed {"method":"sendMessage"}',
            '[2026-11-03 06:10:00] production.WARNING: bottele.telegram_call_failed {"method":"editMessageText","chat_id":1}',
            '[2026-11-03 06:20:00] production.WARNING: bottele.telegram_call_failed {"method":"editMessageText","chat_id":2}',
            '[2026-11-03 06:25:00] production.WARNING: bottele.telegram_call_failed {"method":"getChat","chat_id":"-100","message":"HTTP request returned status code 400:',
            '{\"ok\":false,\"error_code\":400,\"description\":\"Bad Request: chat not found\"}',
            '"} ',
            '[2026-11-03 06:30:00] production.WARNING: bottele.telegram_call_failed {"method":"answerCallbackQuery","chat_id":null}',
            '[2026-11-03 06:40:00] production.ERROR: cURL error 28: timed out for https://app.magnetopay.com/api',
            '[2026-11-03 06:50:00] production.ERROR: Undefined index in App\Services\BotTele\TicketFlow.php:91',
        ])."\n");

        $this->artisan('bottele:health-check')->assertSuccessful();

        Http::assertSentCount(1);
        $report = Http::recorded()[0][0]->data();
        $this->assertSame(self::REPORT_CHAT, $report['chat_id']);
        $text = $report['text'];

        $this->assertStringContainsString('03/11 13:00 – 14:00 WIB', $text);
        $this->assertStringContainsString("1 tiket EXPIRED</b> tanpa ditangani\n• HGT-EXP\n", $text);
        $this->assertStringContainsString("1 tiket di-escalate</b> ke PIC (tidak di-Start 10 menit oleh: drayy)\n• HGT-ESC", $text);
        $this->assertStringContainsString("1 tiket OPEN lebih dari 1 jam</b>", $text);
        $this->assertStringContainsString('• HGT-WAIT', $text);
        $this->assertStringNotContainsString('HGT-WAIT-OLD', $text);
        $this->assertStringContainsString("1 tiket lama ikut diproses</b>", $text);
        $this->assertStringContainsString('4 error bot di log', $text);
        $this->assertStringContainsString('• bottele.telegram_call_failed getChat — Bad Request: chat not found ×1', $text);
        $this->assertStringContainsString('Dugaan: bot belum ada di grup', $text);
        $this->assertStringContainsString('Dugaan: Telegram tidak bisa dihubungi', $text);
        $this->assertStringContainsString('Dugaan: error di kode bot', $text);
        $this->assertStringContainsString('• bottele.telegram_call_failed editMessageText ×2', $text);
        $this->assertStringContainsString('TicketFlow.php:91 ×1', $text);
        $this->assertStringNotContainsString('magnetopay', $text);
        $this->assertStringNotContainsString('answerCallbackQuery', $text);
    }

    public function test_does_nothing_without_a_report_chat(): void
    {
        config(['bottele.health_report_chat_id' => null]);
        $this->ticket('HGT-EXP', ['status' => 'EXPIRED', 'completed_at' => '2026-11-03 13:20:00']);

        $this->artisan('bottele:health-check')->assertSuccessful();

        Http::assertNothingSent();
    }
}
