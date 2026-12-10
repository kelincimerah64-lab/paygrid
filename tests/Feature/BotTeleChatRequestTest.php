<?php

namespace Tests\Feature;

use App\Models\BotPersonnel;
use App\Models\BotSession;
use App\Models\BotTelegramContact;
use App\Models\BotTicket;
use App\Services\BotTele\ChatRequestFlow;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class BotTeleChatRequestTest extends TestCase
{
    use UsesBotTeleDatabase;

    private const GROUP = -1004430917316;

    private const SENDER = 701;

    private const APPROVAL_CHAT = '-1004436542388';

    private int $nextMessageId = 7000;

    protected function setUp(): void
    {
        parent::setUp();

        config(['bottele.request_chat_ids' => [(string) self::GROUP]]);
        Http::fake(['https://api.telegram.org/*' => fn (Request $request) => Http::response([
            'ok' => true,
            'result' => str_ends_with($request->url(), '/sendMessage') ? ['message_id' => ++$this->nextMessageId] : true,
        ])]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-05 09:00:00', 'Asia/Jakarta'));
    }

    private function say(string $text, int $messageId = 2064, int $chatId = self::GROUP, int $userId = self::SENDER): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'hook-secret')->postJson('/api/bottele/webhook', ['message' => [
            'message_id' => $messageId,
            'chat' => ['id' => $chatId, 'type' => 'supergroup', 'title' => 'INACASH x UG (MGX)'],
            'from' => ['id' => $userId, 'first_name' => 'Mike', 'username' => 'mike'],
            'text' => $text,
        ]])->assertOk();
    }

    private function click(string $data, int $userId = self::SENDER, int $messageId = 7001): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'hook-secret')->postJson('/api/bottele/webhook', ['callback_query' => [
            'id' => 'cb1',
            'data' => $data,
            'from' => ['id' => $userId, 'first_name' => 'Mike'],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => self::GROUP, 'type' => 'supergroup', 'title' => 'INACASH x UG (MGX)']],
        ]])->assertOk();
    }

    private function sent(string $method): Collection
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/'.$method))
            ->map(fn (array $pair): array => $pair[0]->data())
            ->values();
    }

    public function test_only_valid_public_ips_count(): void
    {
        $this->assertSame(['18.140.118.249', '43.106.85.193'], ChatRequestFlow::extractIps("WL IP API:\n18.140.118.249\n43.106.85.193, 18.140.118.249"));
        $this->assertSame([], ChatRequestFlow::extractIps('WL 10.0.0.1 192.168.1.1 127.0.0.1 123.45.789.23 versi 1.2.3.4.5 Rp 1.000.000'));
    }

    public function test_an_ip_only_counts_next_to_a_whitelist_word(): void
    {
        foreach (['WL IP 18.140.118.249', 'wl 18.140.118.249', 'mohon whitelist 18.140.118.249', 'White List: 18.140.118.249', 'whitelisting 18.140.118.249',
            'register ip 18.140.118.249', 'Daftarkan IP 18.140.118.249', 'tambah ip 18.140.118.249', 'add IP 18.140.118.249'] as $text) {
            $this->assertSame(['18.140.118.249'], ChatRequestFlow::extractIps($text), $text);
        }
        foreach (['server 18.140.118.249 down', 'IP 18.140.118.249 error', 'bowling 18.140.118.249', 'address 18.140.118.249'] as $text) {
            $this->assertSame([], ChatRequestFlow::extractIps($text), $text);
        }
    }

    public function test_it_stays_off_outside_the_listed_groups(): void
    {
        $this->registerSenderAsPic();
        $this->say('WL 18.140.118.249', chatId: -1009999999999);
        config(['bottele.request_chat_ids' => []]);
        $this->say('WL 18.140.118.249');

        $this->assertSame(0, BotTicket::query()->count());
        Http::assertNothingSent();
    }

    public function test_chat_without_an_ip_is_ignored(): void
    {
        $this->say('selamat pagi, transaksi 10.000 gagal');

        $this->assertSame(0, BotTicket::query()->count());
        Http::assertNothingSent();
    }

    public function test_detected_ip_asks_the_sender_to_confirm_with_full_details(): void
    {
        BotTelegramContact::query()->create(['telegram_username' => 'mike', 'merchant_name' => 'KALIO']);

        $this->say("mohon WL\n18.140.118.249");

        $ticket = BotTicket::query()->sole();
        $this->assertSame(ChatRequestFlow::WAITING_CONFIRMATION, $ticket->status);
        $this->assertSame('IP Whitelist / VPN', $ticket->category);
        $this->assertNull($ticket->approval_group_message_id);
        $this->assertStringContainsString('IP : 18.140.118.249', $ticket->description);
        $this->assertStringContainsString('Merchant : KALIO', $ticket->description);
        $this->assertStringContainsString('Pengirim : @mike (ID 701)', $ticket->description);
        $this->assertStringContainsString('Link : https://t.me/c/4430917316/2064', $ticket->description);

        $card = $this->sent('sendMessage')->sole();
        $this->assertSame(self::GROUP, $card['chat_id']);
        $this->assertSame('ipconfirm_'.$ticket->ticket_id, $card['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        // The sender's message stays: the ticket links to it.
        $this->assertCount(0, $this->sent('deleteMessage'));
    }

    public function test_an_anonymous_admin_ip_request_waits_for_a_registered_pic_who_then_becomes_the_requester(): void
    {
        BotTelegramContact::query()->create(['role' => 'group', 'chat_id' => self::GROUP, 'merchant_name' => 'NP']);
        // Telegram sends an anonymous admin's message "from" @GroupAnonymousBot, signed with their admin title.
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'hook-secret')->postJson('/api/bottele/webhook', ['message' => [
            'message_id' => 2064,
            'chat' => ['id' => self::GROUP, 'type' => 'supergroup', 'title' => 'NP x HG [Script]'],
            'from' => ['id' => (int) ChatRequestFlow::ANONYMOUS_ADMIN, 'is_bot' => true, 'first_name' => 'Group', 'username' => 'GroupAnonymousBot'],
            'sender_chat' => ['id' => self::GROUP, 'type' => 'supergroup'],
            'author_signature' => 'Owner',
            'text' => 'whitelist IP 18.140.118.249',
        ]])->assertOk();
        $ticket = BotTicket::query()->sole();
        $this->assertSame('Admin anonim (Owner)', $ticket->requester_name);
        $this->assertNull($ticket->requester_username);
        $this->assertStringContainsString('Pengirim : Admin anonim (Owner)', $ticket->description);
        $this->assertStringContainsString('Merchant : NP', $ticket->description);
        $this->assertStringNotContainsString('GroupAnonymousBot', $ticket->description);

        // Someone outside the approved list cannot push it through.
        $this->click('ipconfirm_'.$ticket->ticket_id, userId: 905);
        $this->assertSame(ChatRequestFlow::WAITING_CONFIRMATION, $ticket->refresh()->status);
        $this->assertSame('Request anonim hanya bisa dikonfirmasi PIC terdaftar.', $this->sent('answerCallbackQuery')->last()['text']);

        BotTelegramContact::query()->create(['telegram_user_id' => 905, 'merchant_name' => 'NP']);
        $this->click('ipconfirm_'.$ticket->ticket_id, userId: 905);
        $ticket->refresh();
        $this->assertSame('WAITING_APPROVAL', $ticket->status);
        $this->assertSame('905', (string) $ticket->requester_user_id);
        $this->assertSame('Mike', $ticket->requester_name);
        $this->assertStringContainsString('Dikonfirmasi oleh : ID 905 (PIC terdaftar', $ticket->description);
    }

    public function test_only_the_approved_list_can_request_a_whitelist(): void
    {
        // A group registered to a merchant does not make everyone in it a PIC.
        BotTelegramContact::query()->create(['role' => 'group', 'chat_id' => self::GROUP, 'merchant_name' => 'NP']);
        BotTelegramContact::query()->create(['telegram_username' => 'mike', 'chat_id' => -100123, 'merchant_name' => 'Grup lain']);

        $this->say('WL 18.140.118.249');
        $this->say('a@kalio.com', messageId: 2065);

        $this->assertSame(0, BotTicket::query()->count());
        Http::assertNothingSent();
    }

    public function test_support_menu_is_locked_to_listed_people_in_registered_groups_only(): void
    {
        BotTelegramContact::query()->create(['role' => 'group', 'chat_id' => self::GROUP, 'merchant_name' => 'NP']);

        // Not on any list: refused, no menu, no session.
        $this->say('/support');
        $this->assertSame(\App\Services\BotTele\SupportFlow::LOCKED, $this->sent('sendMessage')->sole()['text']);
        $this->assertSame(0, BotSession::query()->count());

        // A PIC (by username), a CS and a notification recipient (by id) all get the menu.
        $this->registerSenderAsPic();
        $this->say('/support', messageId: 2065);
        $this->assertSame(1, BotSession::query()->count());
        $this->assertStringContainsString('kategori', $this->sent('sendMessage')->last()['text']);
        BotSession::query()->delete();
        BotTelegramContact::query()->where('role', 'pic')->delete();
        BotPersonnel::query()->create(['name' => 'CS', 'department' => 'cs', 'telegram_user_id' => (string) self::SENDER]);
        $this->say('/support', messageId: 2066);
        $this->assertSame(1, BotSession::query()->count());

        // A group nobody registered stays open to everyone.
        BotSession::query()->delete();
        $this->say('/support', messageId: 2067, chatId: -1009999999999);
        $this->assertSame(1, BotSession::query()->count());
    }

    public function test_ticket_ids_are_short(): void
    {
        $this->registerSenderAsPic();
        $this->say('WL 18.140.118.249');

        $this->assertMatchesRegularExpression('/^HGT-261105-\d{4}$/', BotTicket::query()->sole()->ticket_id);
    }

    public function test_a_redelivered_update_does_not_make_a_second_ticket(): void
    {
        $this->registerSenderAsPic();
        $this->say('WL 18.140.118.249');
        $this->say('WL 18.140.118.249');

        $this->assertSame(1, BotTicket::query()->count());
    }

    public function test_only_the_sender_can_confirm_then_it_goes_to_the_approval_group(): void
    {
        $this->registerSenderAsPic();
        $this->say('WL 18.140.118.249');
        $ticket = BotTicket::query()->sole();

        $this->click('ipconfirm_'.$ticket->ticket_id, userId: 999);
        $this->assertSame(ChatRequestFlow::WAITING_CONFIRMATION, $ticket->refresh()->status);
        $this->assertSame('Hanya pengirim request yang bisa mengonfirmasi.', $this->sent('answerCallbackQuery')->last()['text']);

        $this->click('ipconfirm_'.$ticket->ticket_id);

        $ticket->refresh();
        $this->assertSame('WAITING_APPROVAL', $ticket->status);
        $this->assertSame('WAITING_APPROVAL', $ticket->approval_status);
        $approval = $this->sent('sendMessage')->last();
        $this->assertSame(self::APPROVAL_CHAT, $approval['chat_id']);
        $this->assertSame('ipapprove_'.$ticket->ticket_id, $approval['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertSame($this->nextMessageId, (int) $ticket->approval_group_message_id);
        $this->assertArrayNotHasKey('reply_markup', $this->sent('editMessageText')->sole());

        // A second click cannot push it to the approval group again.
        $this->click('ipconfirm_'.$ticket->ticket_id);
        $this->assertSame('Request ini sudah diproses.', $this->sent('answerCallbackQuery')->last()['text']);
        $this->assertCount(2, $this->sent('sendMessage'));
    }

    public function test_cancel_removes_the_card_and_keeps_the_row(): void
    {
        $this->registerSenderAsPic();
        $this->say('WL 18.140.118.249');
        $ticket = BotTicket::query()->sole();

        $this->click('ipcancel_'.$ticket->ticket_id);

        $ticket->refresh();
        $this->assertSame('REJECTED', $ticket->status);
        $this->assertSame('Dibatalkan oleh pengirim.', $ticket->last_update);
        $this->assertSame((int) $ticket->merchant_message_id, $this->sent('deleteMessage')->sole()['message_id']);
    }

    public function test_a_message_answering_a_prompt_is_not_detected(): void
    {
        BotSession::upsertFor(self::SENDER, self::GROUP, ['state' => 'WAITING_OTHER_DESCRIPTION', 'category' => 'Others']);

        $this->say('server kami 18.140.118.249 error');

        $ticket = BotTicket::query()->sole();
        $this->assertSame('Others', $ticket->category);
        $this->assertSame('server kami 18.140.118.249 error', $ticket->description);
    }

    private function registerSenderAsPic(): void
    {
        BotTelegramContact::query()->create(['telegram_username' => 'mike', 'merchant_name' => 'KALIO']);
    }

    public function test_only_valid_emails_count(): void
    {
        $this->assertSame(['a.b@kalio.com', 'c@kalio.co.id'], ChatRequestFlow::extractEmails('tolong a.b@kalio.com, c@kalio.co.id. a.b@kalio.com ya @mike x@y'));
    }

    public function test_an_email_from_someone_who_is_not_a_pic_is_ignored(): void
    {
        $this->say('email saya a@kalio.com');

        $this->assertSame(0, BotTicket::query()->count());
        Http::assertNothingSent();
    }

    public function test_an_email_from_a_pic_offers_create_or_reset_and_only_the_sender_can_choose(): void
    {
        $this->registerSenderAsPic();

        $this->say('a@kalio.com');

        $ticket = BotTicket::query()->sole();
        $this->assertStringContainsString('Email : a@kalio.com', $ticket->description);
        $keyboard = $this->sent('sendMessage')->sole()['reply_markup']['inline_keyboard'];
        $this->assertSame('emailcreate_'.$ticket->ticket_id, $keyboard[0][0]['callback_data']);
        $this->assertSame('emailreset_'.$ticket->ticket_id, $keyboard[0][1]['callback_data']);

        $this->click('emailreset_'.$ticket->ticket_id, userId: 999);
        $this->assertSame(ChatRequestFlow::WAITING_CONFIRMATION, $ticket->refresh()->status);
    }

    public function test_an_ip_takes_priority_over_an_email_in_the_same_chat(): void
    {
        $this->registerSenderAsPic();

        $this->say('a@kalio.com WL 18.140.118.249');

        $this->assertSame('IP Whitelist / VPN', BotTicket::query()->sole()->category);
    }

    public function test_reset_password_needs_approval_with_a_check_and_no_password(): void
    {
        $this->registerSenderAsPic();
        $this->say('a@kalio.com');
        $ticket = BotTicket::query()->sole();

        $this->click('emailreset_'.$ticket->ticket_id);

        $ticket->refresh();
        $this->assertSame('Reset Password', $ticket->category);
        $this->assertSame('WAITING_APPROVAL', $ticket->status);
        $this->assertStringContainsString('Password baru dikirim manual', $ticket->description);
        $approval = $this->sent('sendMessage')->last();
        $this->assertSame(self::APPROVAL_CHAT, $approval['chat_id']);
        $this->assertStringContainsString('Pastikan email terdaftar', $approval['text']);
        $this->assertNull($ticket->cs_group_message_id);
    }

    public function test_resolving_a_reset_password_ticket_pushes_to_the_password_sender_only(): void
    {
        config(['bottele.password_sender_chat_ids' => ['555', '556']]);
        $this->registerSenderAsPic();
        $this->say('a@kalio.com');
        $reset = BotTicket::query()->sole();
        $this->click('emailreset_'.$reset->ticket_id);
        $reset->update(['status' => 'ON_PROGRESS', 'assigned_user_id' => self::SENDER, 'assigned_name' => 'Mike', 'started_at' => '2026-11-05 09:00:00', 'assigned_at' => '2026-11-05 09:00:00']);

        $this->click('resolve_'.$reset->ticket_id);

        $this->assertSame('RESOLVED', $reset->refresh()->status);
        $this->assertSame('556', $this->sent('sendMessage')->last()['chat_id']);
        $push = $this->sent('sendMessage')->where('chat_id', '555')->sole();
        $this->assertStringContainsString('a@kalio.com', $push['text']);
        $this->assertStringContainsString('Kirim password baru secara manual', $push['text']);

        $other = BotTicket::query()->create(['ticket_id' => 'HGT-OTHER', 'category' => 'Others', 'status' => 'ON_PROGRESS', 'assigned_user_id' => self::SENDER, 'assigned_name' => 'Mike', 'source_chat_id' => self::GROUP, 'created_at' => '2026-11-05 09:00:00', 'assigned_at' => '2026-11-05 09:00:00', 'started_at' => '2026-11-05 09:00:00']);
        $this->click('resolve_'.$other->ticket_id);

        $this->assertSame('RESOLVED', $other->refresh()->status);
        $this->assertCount(1, $this->sent('sendMessage')->where('chat_id', '555'));
    }

    public function test_create_user_hands_over_to_the_existing_form(): void
    {
        $this->registerSenderAsPic();
        $this->say('a@kalio.com');
        $ticket = BotTicket::query()->sole();

        $this->click('emailcreate_'.$ticket->ticket_id);

        $this->assertSame(0, BotTicket::query()->count());
        $this->assertSame('WAITING_CREATE_USER_DETAILS', BotSession::for(self::SENDER, self::GROUP)->state);
        $this->assertSame(7001, $this->sent('deleteMessage')->sole()['message_id']);

        $this->say("KALIO\nKALIO Group\na@kalio.com\nMaster", messageId: 2065);

        $created = BotTicket::query()->sole();
        $this->assertSame('Create User', $created->category);
        $this->assertSame('WAITING_APPROVAL', $created->status);
        $this->assertNull($created->cs_group_message_id);
        $approval = $this->sent('sendMessage')->last();
        $this->assertSame(self::APPROVAL_CHAT, $approval['chat_id']);
        $this->assertStringContainsString('Pastikan merchant, email, dan role', $approval['text']);
    }

    public function test_cancel_on_an_email_question_removes_the_card(): void
    {
        $this->registerSenderAsPic();
        $this->say('a@kalio.com');
        $ticket = BotTicket::query()->sole();

        $this->click('ipcancel_'.$ticket->ticket_id);

        $this->assertSame('REJECTED', $ticket->refresh()->status);
        $this->assertSame((int) $ticket->merchant_message_id, $this->sent('deleteMessage')->sole()['message_id']);
    }
}
