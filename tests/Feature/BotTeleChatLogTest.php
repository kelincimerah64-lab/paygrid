<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

    public function test_private_chats_and_empty_messages_are_not_kept(): void
    {
        $this->deliver(['message_id' => 20, 'text' => 'halo bot'], 'private');
        $this->deliver(['message_id' => 21, 'sticker' => ['file_id' => 's']]);

        $this->assertSame(0, DB::connection('bottele')->table('bot_chat_log')->count());
    }
}
