<?php

namespace Tests\Feature;

use App\Models\BotPersonnel;
use App\Models\BotTelegramContact;
use App\Models\User;
use App\Services\BotTele\CsPoints;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class BotDirectoryTest extends TestCase
{
    use RefreshDatabase;
    use UsesBotTeleDatabase;

    private function csPusat(): User
    {
        return User::factory()->create(['role' => 'cs_pusat', 'is_active' => true]);
    }

    public function test_cs_pusat_sees_the_page_in_the_menu(): void
    {
        BotTelegramContact::query()->create(['role' => 'pic', 'telegram_username' => 'ugcspga', 'merchant_name' => 'UG']);
        config(['bottele.request_chat_ids' => ['-1001234567890']]);
        $this->actingAs($this->csPusat());

        $this->get(route('center-support.bot-directory'))
            ->assertOk()
            ->assertSee('PIC Merchant (Approved List)')
            ->assertSee('@ugcspga')
            ->assertSee('-1001234567890')
            ->assertSee('Diatur tim teknis');
        $this->get(route('center-support.tickets'))->assertSee(route('center-support.bot-directory'));
    }

    public function test_other_roles_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'cs', 'is_active' => true]));

        $this->get(route('center-support.bot-directory'))->assertForbidden();
    }

    public function test_adding_and_removing_entries_changes_what_the_bot_uses(): void
    {
        $this->actingAs($this->csPusat());

        // A PIC by @username alone; the @ is stripped.
        $this->post(route('center-support.bot-directory.store'), ['role' => 'pic', 'telegram_username' => '@NPmanager', 'merchant_name' => 'NP'])
            ->assertSessionHas('status', 'PIC berhasil ditambahkan.');
        $this->assertSame(['NP'], BotTelegramContact::merchantsFor(1, 'NPmanager', -100)->all());

        // CS and Tech Support have their own page: the bot reads its CS from there, and this page no longer takes the role.
        $this->post(route('center-support.bot-directory.store'), ['role' => 'cs', 'name' => 'Resha Wijaya', 'telegram_user_id' => '8305659435'])->assertSessionHasErrors('role');
        $person = BotPersonnel::query()->create(['name' => 'Resha Wijaya', 'department' => 'cs', 'telegram_user_id' => '8305659435']);
        $this->assertTrue(CsPoints::isCs('8305659435'));

        $this->post(route('center-support.bot-directory.store'), ['role' => 'notify', 'name' => 'Michael', 'telegram_user_id' => '8254880804']);
        $this->assertContains('8254880804', BotTelegramContact::notifyChatIds('bottele.password_sender_chat_ids'));

        $this->post(route('center-support.bot-directory.store'), ['role' => 'group', 'name' => 'NP x HG', 'chat_id' => '-1003585964805', 'merchant_name' => 'NP']);
        $this->assertContains('-1003585964805', BotTelegramContact::requestChatIds());
        $this->assertSame(['NP'], BotTelegramContact::merchantsOfGroup('-1003585964805')->all());
        // A group entry never makes its members PICs.
        $this->assertTrue(BotTelegramContact::merchantsFor(2, 'someone', '-1003585964805')->isEmpty());

        $person->update(['status' => 'inactive']);
        $this->assertFalse(CsPoints::isCs('8305659435'));
    }

    public function test_bad_or_duplicate_input_is_refused(): void
    {
        $this->actingAs($this->csPusat());

        $this->post(route('center-support.bot-directory.store'), ['role' => 'pic', 'merchant_name' => 'NP'])
            ->assertSessionHasErrors(['telegram_user_id' => 'Isi @username atau user ID Telegram.']);
        $this->post(route('center-support.bot-directory.store'), ['role' => 'group', 'chat_id' => '1003585964805', 'merchant_name' => 'NP'])
            ->assertSessionHasErrors('chat_id');

        $this->post(route('center-support.bot-directory.store'), ['role' => 'notify', 'name' => 'A', 'telegram_user_id' => '123456']);
        $this->post(route('center-support.bot-directory.store'), ['role' => 'notify', 'name' => 'B', 'telegram_user_id' => '123456'])
            ->assertSessionHasErrors(['contact' => 'Penerima notifikasi ini sudah terdaftar.']);
        $this->assertSame(0, BotTelegramContact::query()->where('role', 'pic')->count());
        $this->assertSame(1, BotTelegramContact::query()->where('role', 'notify')->count());
    }
}
