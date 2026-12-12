<?php

namespace Tests\Feature;

use App\Jobs\DescribeChatImage;
use App\Services\BotTele\ImageReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class ChatLogWhatsAppAndImagesTest extends TestCase
{
    use UsesBotTeleDatabase;

    private const SALDO = '120363429687100596@g.us';

    private const KEY = 'hook-key';

    /** A real 1x1 png, so the type check sees an image. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.co_webhook.hmac_key' => self::KEY,
            'services.co_webhook.record_chats' => self::SALDO.'=S1 CS INA Pagi',
            'services.co_webhook.waha_url' => 'http://waha.test',
            'services.co_webhook.waha_key' => 'waha-secret',
            'services.llm' => ['base_url' => 'http://llm.test/v1', 'api_key' => 'k', 'model' => 'm'],
            'services.telegram_bot.bot_token' => 'TOKEN',
        ]);
        Queue::fake();
        Http::fake(['http://127.0.0.1:8787/*' => Http::response(['ok' => true])]);
    }

    private function webhook(array $payload, string $event = 'message'): void
    {
        $body = json_encode(['event' => $event, 'session' => 'co-paygrid', 'payload' => $payload + ['id' => 'false_'.self::SALDO.'_ABC_lid', 'from' => self::SALDO, 'fromMe' => false, 'timestamp' => 1796000000, 'body' => '', 'hasMedia' => false, '_data' => ['notifyName' => 'Alessia']]]);
        $this->call('POST', '/api/co-webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_HMAC' => hash_hmac('sha512', $body, self::KEY)], $body)->assertOk();
    }

    public function test_messages_of_the_recorded_whatsapp_groups_are_kept_once_with_the_group_name(): void
    {
        $this->webhook(['body' => 'update saldo pukul 14.14']);
        $this->webhook(['body' => 'update saldo pukul 14.14']);

        $rows = DB::connection('bottele')->table('bot_chat_log')->get();
        $this->assertCount(1, $rows);
        $this->assertSame([self::SALDO, 'S1 CS INA Pagi', 'Alessia', 'update saldo pukul 14.14', 0], [$rows[0]->chat_id, $rows[0]->chat_title, $rows[0]->name, $rows[0]->text, $rows[0]->has_photo]);
    }

    public function test_other_groups_the_bots_own_messages_and_other_events_are_not_kept(): void
    {
        $this->webhook(['from' => '120363000000000000@g.us', 'body' => 'grup lain']);
        $this->webhook(['body' => 'pengingat dari bot', 'fromMe' => true]);
        $this->webhook(['body' => 'reaksi'], 'message.reaction');
        $this->webhook(['body' => '']);

        $this->assertSame(0, DB::connection('bottele')->table('bot_chat_log')->count());
    }

    public function test_a_whatsapp_picture_is_kept_and_queued_for_reading(): void
    {
        $this->webhook(['id' => 'false_g_PIC_lid', 'body' => 'bukti', 'hasMedia' => true, 'media' => ['url' => 'http://localhost:3000/api/files/co-paygrid/x.jpeg', 'mimetype' => 'image/jpeg']]);
        $this->webhook(['id' => 'false_g_VID_lid', 'hasMedia' => true, 'media' => ['url' => 'http://localhost:3000/api/files/co-paygrid/y.mp4', 'mimetype' => 'video/mp4']]);

        $this->assertSame(1, DB::connection('bottele')->table('bot_chat_log')->where('has_photo', 1)->count());
        Queue::assertPushed(DescribeChatImage::class, 1);
        Queue::assertPushed(fn (DescribeChatImage $job) => $job->source === 'wa' && $job->messageId === 'false_g_PIC_lid' && $job->ref === 'http://localhost:3000/api/files/co-paygrid/x.jpeg' && $job->queue === 'assistant');
    }

    public function test_the_job_fetches_a_whatsapp_picture_from_waha_by_path_reads_it_and_keeps_the_text(): void
    {
        DB::connection('bottele')->table('bot_chat_log')->insert(['chat_id' => self::SALDO, 'message_id' => 'm1', 'has_photo' => 1, 'created_at' => now()]);
        Http::fake([
            'waha.test/*' => Http::response(base64_decode(self::PNG)),
            'llm.test/*' => Http::response(['choices' => [['message' => ['content' => "<think>x</think>Transfer berhasil\nRp 1.500.000"]]]]),
        ]);

        (new DescribeChatImage(self::SALDO, 'm1', 'wa', 'http://localhost:3000/api/files/co-paygrid/x.jpeg'))->handle(app(ImageReader::class));

        $this->assertSame('Transfer berhasil Rp 1.500.000', DB::connection('bottele')->table('bot_chat_log')->value('image_text'));
        Http::assertSent(fn ($r) => $r->url() === 'http://waha.test/api/files/co-paygrid/x.jpeg' && $r->hasHeader('X-Api-Key', 'waha-secret'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'llm.test') && str_starts_with($r['messages'][0]['content'][1]['image_url']['url'], 'data:image/png;base64,'));
    }

    public function test_the_job_fetches_a_telegram_picture_and_a_non_image_is_refused(): void
    {
        DB::connection('bottele')->table('bot_chat_log')->insert(['chat_id' => '-100', 'message_id' => '7', 'has_photo' => 1, 'created_at' => now()]);
        Http::fake([
            'api.telegram.org/botTOKEN/getFile*' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/f.jpg']]),
            'api.telegram.org/file/botTOKEN/photos/f.jpg' => Http::response(base64_decode(self::PNG)),
            'llm.test/*' => Http::response(['choices' => [['message' => ['content' => 'Tangkapan layar saldo']]]]),
        ]);

        (new DescribeChatImage('-100', '7', 'telegram', 'FILEID'))->handle(app(ImageReader::class));
        $this->assertSame('Tangkapan layar saldo', DB::connection('bottele')->table('bot_chat_log')->value('image_text'));

        $this->expectExceptionMessage('bukan jpeg, png, atau webp');
        app(ImageReader::class)->describe('<html>bukan gambar</html>');
    }

    public function test_a_failed_telegram_download_never_shows_the_bot_token(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response('', 500)]);

        try {
            (new DescribeChatImage('-100', '7', 'telegram', 'FILEID'))->handle(app(ImageReader::class));
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('TOKEN', $e->getMessage());
        }
    }

    public function test_the_digest_endpoint_and_the_chat_answer_carry_what_was_read_from_pictures(): void
    {
        config(['services.saldo_reports.token' => 'co-secret']);
        DB::connection('bottele')->table('bot_chat_log')->insert([
            ['chat_id' => self::SALDO, 'chat_title' => 'S1', 'message_id' => 'a', 'name' => 'A', 'text' => 'bukti', 'has_photo' => 1, 'image_text' => 'Rp 1.500.000', 'created_at' => now()->subHour()],
            ['chat_id' => self::SALDO, 'chat_title' => 'S1', 'message_id' => 'b', 'name' => 'A', 'text' => null, 'has_photo' => 1, 'image_text' => null, 'created_at' => now()->subHour()],
        ]);

        $messages = $this->getJson('/api/chat-digest', ['Authorization' => 'Bearer co-secret'])->assertOk()->json('groups.0.messages');
        $this->assertSame(['Rp 1.500.000', null], array_column($messages, 'image_text'));

        Http::fake(['llm.test/*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);
        app(\App\Services\BotTele\ChatAnswer::class)->ask('ada apa di S1?');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'llm.test') && str_contains($r['messages'][0]['content'], '[foto: Rp 1.500.000]') && str_contains($r['messages'][0]['content'], '[foto]'));
    }
}
