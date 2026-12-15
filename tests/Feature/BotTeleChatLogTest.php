<?php

namespace Tests\Feature;

use App\Jobs\SendMentionNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class BotTeleChatLogTest extends TestCase
{
    use UsesBotTeleDatabase;

    private const GROUP = -1004430917316;

    protected function setUp(): void
    {
        parent::setUp();

        // A picture queues its reading; that part is tested in ChatLogWhatsAppAndImagesTest.
        \Illuminate\Support\Facades\Queue::fake();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    private function deliver(array $message, string $type = 'supergroup'): void
    {
        $message += ['chat' => ['id' => self::GROUP, 'type' => $type, 'title' => 'Toko A'], 'from' => ['id' => 901, 'first_name' => 'Andi', 'last_name' => 'Toko', 'username' => 'andi']];
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'hook-secret')->postJson('/api/bottele/webhook', ['message' => $message])->assertOk();
    }

    public function test_the_text_and_pictures_of_group_messages_are_kept_once(): void
    {
        $this->deliver(['message_id' => 10, 'text' => 'saldo belum masuk kak']);
        $this->deliver(['message_id' => 10, 'text' => 'saldo belum masuk kak']);
        $this->deliver(['message_id' => 11, 'caption' => 'bukti transfer', 'photo' => [['file_id' => 'small', 'width' => 90, 'height' => 90], ['file_id' => 'big', 'width' => 900, 'height' => 900]]]);

        $rows = DB::connection('bottele')->table('bot_chat_log')->orderBy('message_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['Toko A', 'Andi Toko', 'andi', 'saldo belum masuk kak', 0], [$rows[0]->chat_title, $rows[0]->name, $rows[0]->username, $rows[0]->text, $rows[0]->has_photo]);
        $this->assertSame(['bukti transfer', 1, 'big'], [$rows[1]->text, $rows[1]->has_photo, $rows[1]->photo_file_id]);
    }

    public function test_a_sender_named_unknown_is_shown_with_the_username(): void
    {
        $this->assertSame('U N K N O W N (@kambingcuan)', \App\Services\BotTele\ChatLog::sender('U N K N O W N', 'kambingcuan'));
        $this->assertSame('Unknown (@x)', \App\Services\BotTele\ChatLog::sender('Unknown', 'x'));
        $this->assertSame('@x', \App\Services\BotTele\ChatLog::sender('', 'x'));
        $this->assertSame('U N K N O W N (@kambingcuan, id 8004398701)', \App\Services\BotTele\ChatLog::sender('U N K N O W N', 'kambingcuan', 8004398701));
        $this->assertSame('U N K N O W N (id 5)', \App\Services\BotTele\ChatLog::sender('U N K N O W N', null, 5));
        $this->assertSame('https://t.me/c/4430917316/30', \App\Services\BotTele\ChatLog::messageLink(-1004430917316, 30));
        $this->assertNull(\App\Services\BotTele\ChatLog::messageLink(-555, 30));
        $this->assertSame('Andi Toko', \App\Services\BotTele\ChatLog::sender('Andi Toko', 'andi'));
        $this->assertSame('U N K N O W N', \App\Services\BotTele\ChatLog::sender('U N K N O W N', null));
        $this->assertSame('Tanpa nama', \App\Services\BotTele\ChatLog::sender(null, null));
    }

    public function test_a_tag_of_the_configured_person_goes_to_their_whatsapp_once_per_group_for_a_while(): void
    {
        config(['services.mention_notice' => ['username' => 'michaellearns9388', 'wa' => '+1 (484) 638-7918']]);

        $this->deliver(['message_id' => 30, 'text' => 'Koh @MichaelLearns9388 tolong cek saldo ini']);
        $this->deliver(['message_id' => 31, 'text' => '@michaellearns9388 kok belum masuk?']);

        Queue::assertPushed(SendMentionNotice::class, 1);
        Queue::assertPushed(SendMentionNotice::class, fn (SendMentionNotice $job) => $job->wa === '14846387918'
            && str_contains($job->text, 'Toko A') && str_contains($job->text, 'Andi Toko') && str_contains($job->text, 'tolong cek saldo ini')
            && str_contains($job->text, 'Telegram ID: 901') && str_contains($job->text, 'Link: https://t.me/c/4430917316/30'));
    }

    public function test_no_notice_when_off_when_the_person_writes_or_when_only_a_similar_name_is_tagged(): void
    {
        $this->deliver(['message_id' => 40, 'text' => '@michaellearns9388 halo']);
        config(['services.mention_notice' => ['username' => 'michaellearns9388', 'wa' => '14846387918']]);
        $this->deliver(['message_id' => 41, 'text' => '@michaellearns93889 halo']);
        $this->deliver(['message_id' => 42, 'text' => 'ini @michaellearns9388 sendiri', 'from' => ['id' => 5, 'first_name' => 'Michael', 'username' => 'Michaellearns9388']]);

        Queue::assertNotPushed(SendMentionNotice::class);
    }

    public function test_the_notice_job_sends_the_text_through_waha_from_the_co_session(): void
    {
        config(['services.co_webhook.waha_url' => 'http://waha.test', 'services.co_webhook.waha_key' => 'k', 'services.co_webhook.waha_session' => 'co-paygrid']);
        Http::fake(['waha.test/*' => Http::response(['id' => 'x'], 201)]);

        (new SendMentionNotice('14846387918', 'Kamu di-tag'))->handle();

        Http::assertSent(fn ($request) => $request->url() === 'http://waha.test/api/sendText' && $request->hasHeader('X-Api-Key', 'k')
            && $request['session'] === 'co-paygrid' && $request['chatId'] === '14846387918@c.us' && $request['text'] === 'Kamu di-tag');
    }

    private function botMoved(string $old, string $new, string $type = 'supergroup', int $date = 1800000000): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'hook-secret')->postJson('/api/bottele/webhook', ['my_chat_member' => [
            'chat' => ['id' => -1009998887776, 'type' => $type, 'title' => 'NP x 7N CS SUPPORT'],
            'from' => ['id' => 7, 'first_name' => 'Michael', 'last_name' => 'Learns'],
            'date' => $date,
            'old_chat_member' => ['status' => $old],
            'new_chat_member' => ['status' => $new],
        ]])->assertOk();
    }

    public function test_a_group_is_listed_as_soon_as_the_bot_is_added_to_it(): void
    {
        $this->botMoved('left', 'member');
        $this->botMoved('left', 'member');

        $rows = DB::connection('bottele')->table('bot_chat_log')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(['-1009998887776', 'NP x 7N CS SUPPORT', 'Sistem', 'Bot ditambahkan ke grup oleh Michael Learns'], [(string) $rows[0]->chat_id, $rows[0]->chat_title, $rows[0]->name, $rows[0]->text]);
    }

    public function test_other_changes_of_the_bots_place_in_a_chat_are_not_kept(): void
    {
        $this->botMoved('member', 'administrator');
        $this->botMoved('member', 'left');
        $this->botMoved('left', 'kicked');
        $this->botMoved('left', 'member', 'private');

        $this->assertSame(0, DB::connection('bottele')->table('bot_chat_log')->count());
    }

    public function test_private_chats_and_empty_messages_are_not_kept(): void
    {
        $this->deliver(['message_id' => 20, 'text' => 'halo bot'], 'private');
        $this->deliver(['message_id' => 21, 'sticker' => ['file_id' => 's']]);

        $this->assertSame(0, DB::connection('bottele')->table('bot_chat_log')->count());
    }
}
