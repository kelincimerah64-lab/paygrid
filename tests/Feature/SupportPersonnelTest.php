<?php

namespace Tests\Feature;

use App\Models\BalanceReportLine;
use App\Models\BotPersonnel;
use App\Models\BotTelegramContact;
use App\Models\User;
use App\Services\BotTele\CsPoints;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class SupportPersonnelTest extends TestCase
{
    use RefreshDatabase;
    use UsesBotTeleDatabase;

    private function csPusat(): User
    {
        return User::factory()->create(['role' => 'cs_pusat', 'is_active' => true]);
    }

    private function person(array $overrides = []): BotPersonnel
    {
        return BotPersonnel::query()->create($overrides + ['name' => 'Naela', 'department' => 'cs', 'shift' => 1]);
    }

    public function test_a_person_is_added_with_a_clean_phone_number_and_found_on_the_page(): void
    {
        $this->actingAs($this->csPusat());

        $this->post(route('center-support.personnel.store'), ['name' => 'Naela', 'department' => 'cs', 'phone' => '0819-5202-3038', 'shift' => '1', 'status' => 'active', 'telegram_user_id' => '8305659435'])
            ->assertSessionHas('status');

        $person = BotPersonnel::query()->sole();
        $this->assertSame('6281952023038', $person->phone);
        $this->get(route('center-support.personnel'))->assertOk()->assertSee('Naela')->assertSee($person->employeeId())->assertSee('CS &amp; Tech Support Management', false);
        $this->get(route('center-support.personnel', ['q' => 'nobody']))->assertViewHas('people', fn ($p) => $p->isEmpty());
        $this->get(route('center-support.personnel', ['person' => $person->id]))->assertSee('value="8305659435"', false);
    }

    public function test_a_person_can_be_changed_and_a_nonactive_one_leaves_the_default_list(): void
    {
        $this->actingAs($this->csPusat());
        $person = $this->person();

        $this->post(route('center-support.personnel.update', $person), ['name' => 'Naela W', 'department' => 'tech', 'status' => 'inactive', 'shift' => '2'])->assertSessionHas('status');

        $this->assertSame(['Naela W', 'tech', 'inactive', 2], [$person->fresh()->name, $person->fresh()->department, $person->fresh()->status, $person->fresh()->shift]);
        $this->get(route('center-support.personnel'))->assertViewHas('people', fn ($p) => $p->isEmpty());
        $this->get(route('center-support.personnel', ['status' => 'all']))->assertViewHas('people', fn ($p) => $p->count() === 1);
    }

    public function test_the_same_phone_or_telegram_id_cannot_belong_to_two_people_and_bad_input_is_refused(): void
    {
        $this->actingAs($this->csPusat());
        $this->person(['phone' => '6281952023038', 'telegram_user_id' => '8305659435']);

        $this->post(route('center-support.personnel.store'), ['name' => 'B', 'department' => 'cs', 'status' => 'active', 'phone' => '081952023038'])->assertSessionHasErrors('phone');
        $this->post(route('center-support.personnel.store'), ['name' => 'B', 'department' => 'cs', 'status' => 'active', 'telegram_user_id' => '8305659435'])->assertSessionHasErrors('telegram_user_id');
        $this->post(route('center-support.personnel.store'), ['name' => 'B', 'department' => 'cs', 'status' => 'active', 'telegram_user_id' => 'abc'])->assertSessionHasErrors('telegram_user_id');
        $this->post(route('center-support.personnel.store'), ['name' => '', 'department' => 'boss', 'status' => 'active'])->assertSessionHasErrors(['name', 'department']);
        $this->post(route('center-support.personnel.store'), ['name' => 'B', 'department' => 'cs', 'status' => 'active', 'shift' => '4'])->assertSessionHasErrors('shift');

        $this->assertSame(1, BotPersonnel::query()->count());
    }

    public function test_a_refused_edit_says_why_inside_the_form_and_keeps_what_was_typed(): void
    {
        $this->actingAs($this->csPusat());
        $this->person(['name' => 'Rizal', 'phone' => '6281952023038']);
        $naela = $this->person(['name' => 'Naela Wijaya']);

        $this->followingRedirects()->from(route('center-support.personnel', ['person' => $naela->id]))
            ->post(route('center-support.personnel.update', $naela), ['name' => 'Naela Wijaya', 'callsign' => 'Naela W', 'department' => 'cs', 'status' => 'active', 'phone' => '081952023038'])
            ->assertSee('Belum tersimpan', false)
            ->assertSee('Nomor WhatsApp ini sudah terdaftar di orang lain.')
            ->assertSee('value="Naela W"', false);
        $this->assertNull($naela->fresh()->phone);
    }

    public function test_only_cs_pusat_can_open_it(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'cs', 'is_active' => true]));

        $this->get(route('center-support.personnel'))->assertForbidden();
        $this->post(route('center-support.personnel.store'), ['name' => 'X', 'department' => 'cs', 'status' => 'active'])->assertForbidden();
        $this->assertSame(0, BotPersonnel::query()->count());
    }

    public function test_the_bot_knows_the_active_cs_with_a_telegram_id_and_nobody_else(): void
    {
        $this->person(['name' => 'Aktif', 'telegram_user_id' => '801']);
        $this->person(['name' => 'Tech', 'department' => 'tech', 'telegram_user_id' => '802']);
        $this->person(['name' => 'Libur', 'telegram_user_id' => '803', 'status' => 'inactive']);
        $this->person(['name' => 'Tanpa Telegram']);

        $this->assertTrue(CsPoints::isCs('801'));
        $this->assertFalse(CsPoints::isCs('802'));
        $this->assertFalse(CsPoints::isCs('803'));
        // Everyone on the team may open /support in a registered group, tech and CS alike.
        $this->assertTrue(BotTelegramContact::isRegistered('802', null));
        $this->assertFalse(BotTelegramContact::isRegistered('803', null));
    }

    public function test_a_day_that_differs_overrides_the_usual_shift_and_can_be_put_back(): void
    {
        $this->actingAs($this->csPusat());
        $person = $this->person(['shift' => 1]);
        $other = $this->person(['name' => 'Lain', 'shift' => 1]);
        $day = CarbonImmutable::parse('2026-12-08', 'Asia/Jakarta');

        $this->post(route('center-support.personnel.schedule'), ['personnel_id' => $person->id, 'from' => '2026-12-08', 'to' => '2026-12-09', 'shift' => '0'])->assertSessionHas('status');
        $this->post(route('center-support.personnel.schedule'), ['personnel_id' => $person->id, 'from' => '2026-12-10', 'shift' => '3']);

        $this->assertSame([$person->id => 0, $other->id => 1], BotPersonnel::shiftsOn($day));
        $this->assertSame(0, BotPersonnel::shiftsOn($day->addDay())[$person->id]);
        $this->assertSame(3, BotPersonnel::shiftsOn($day->addDays(2))[$person->id]);
        $this->assertSame(1, BotPersonnel::shiftsOn($day->addDays(3))[$person->id]);
        $this->get(route('center-support.personnel', ['week' => '2026-12-08']))->assertOk()->assertSee('07/12')->assertSee('13/12');

        $this->post(route('center-support.personnel.schedule'), ['personnel_id' => $person->id, 'from' => '2026-12-08', 'to' => '2026-12-10', 'shift' => 'default']);
        $this->assertSame(1, BotPersonnel::shiftsOn($day)[$person->id]);
    }

    public function test_each_shift_of_the_week_lists_its_people_by_callsign_or_else_by_name_and_the_table_has_no_leader_badge(): void
    {
        $this->actingAs($this->csPusat());
        $this->person(['name' => 'Budi Santoso', 'callsign' => 'Gordon', 'shift' => 1, 'is_leader' => true]);
        $this->person(['name' => 'Tanpa Callsign', 'shift' => 1]);
        $this->person(['name' => 'Malam', 'callsign' => 'Felix', 'shift' => 3]);

        $response = $this->get(route('center-support.personnel', ['week' => '2026-12-08']))->assertOk();

        $monday = $response->viewData('week')->first();
        $this->assertSame(['Gordon', 'Tanpa Callsign'], $monday['shifts'][1]['names']->all());
        $this->assertSame(['Felix'], $monday['shifts'][3]['names']->all());
        // The leader of the shift is shown by callsign too, not by real name.
        $this->assertSame('Gordon', $monday['shifts'][1]['leader']);
        $this->assertNull($monday['shifts'][3]['leader']);
        $this->assertSame([], $monday['shifts'][2]['names']->all());
        $response->assertSee('Gordon, Tanpa Callsign')->assertDontSee('<span class="badge">Leader</span>', false);
    }

    public function test_the_position_is_one_of_the_dropdown_choices_but_an_older_typed_one_stays_editable(): void
    {
        $this->actingAs($this->csPusat());
        $person = $this->person(['name' => 'Lama', 'position' => 'Shift Leader']);
        $fields = fn (array $extra) => $extra + ['name' => 'Lama', 'department' => 'cs', 'status' => 'active'];

        $this->post(route('center-support.personnel.update', $person), $fields(['position' => 'Bos Besar']))->assertSessionHasErrors('position');
        $this->assertSame('Shift Leader', $person->fresh()->position);

        // The old value is kept when the person is saved without touching it, and is offered in the list.
        $this->post(route('center-support.personnel.update', $person), $fields(['position' => 'Shift Leader']))->assertSessionHasNoErrors();
        $this->get(route('center-support.personnel', ['person' => $person->id]))->assertSee('Shift Leader (lama)', false)->assertSee('<option value="CS Lead"', false);

        $this->post(route('center-support.personnel.update', $person), $fields(['position' => 'CS Lead']))->assertSessionHasNoErrors();
        $this->assertSame('CS Lead', $person->fresh()->position);

        $this->post(route('center-support.personnel.store'), $fields(['name' => 'Baru', 'position' => 'Shift Leader']))->assertSessionHasErrors('position');
    }

    public function test_a_bad_schedule_is_refused(): void
    {
        $this->actingAs($this->csPusat());
        $person = $this->person();

        $this->post(route('center-support.personnel.schedule'), ['personnel_id' => 999, 'from' => '2026-12-08', 'shift' => '1'])->assertSessionHasErrors('personnel_id');
        $this->post(route('center-support.personnel.schedule'), ['personnel_id' => $person->id, 'from' => '2026-12-10', 'to' => '2026-12-08', 'shift' => '1'])->assertSessionHasErrors('to');
        $this->post(route('center-support.personnel.schedule'), ['personnel_id' => $person->id, 'from' => '2026-12-08', 'to' => '2027-03-01', 'shift' => '1'])->assertSessionHasErrors('to');
        $this->post(route('center-support.personnel.schedule'), ['personnel_id' => $person->id, 'from' => '2026-12-08', 'shift' => '9'])->assertSessionHasErrors('shift');
    }

    public function test_the_balance_report_shows_the_cs_name_from_the_list_and_the_headers_koh_michael_asked_for(): void
    {
        $this->person(['name' => 'Naela Lengkap', 'callsign' => 'Naela (callsign)', 'phone' => '6281952023038']);
        $this->person(['name' => 'Tanpa Callsign', 'phone' => '6288888888888']);
        foreach (['Durpay' => 11012166574, 'TGP' => 47875324799, 'Nobu E-wallet' => 3945568517, 'Kitatrust' => 21588257525] as $account => $amount) {
            BalanceReportLine::query()->create(['message_id' => 'm1', 'account' => $account, 'amount' => $amount, 'reported_at' => '2026-12-10 09:20:00', 'reporter_name' => 'CS INA - Naela', 'reporter_phone' => '6281952023038']);
        }
        BalanceReportLine::query()->create(['message_id' => 'm3', 'account' => 'TGP', 'amount' => 2, 'reported_at' => '2026-12-10 11:20:00', 'reporter_name' => 'WA Nama', 'reporter_phone' => '6288888888888']);
        BalanceReportLine::query()->create(['message_id' => 'm2', 'account' => 'TGP', 'amount' => 1, 'reported_at' => '2026-12-10 10:20:00', 'reporter_name' => 'Orang Lain', 'reporter_phone' => '6289999999999']);

        $this->actingAs($this->csPusat())->get(route('center-support.balance-report', ['date' => '2026-12-10']))
            ->assertOk()
            ->assertSee('Daily Balance Report')
            ->assertSee('Naela (callsign)')
            ->assertDontSee('Naela Lengkap')
            ->assertDontSee('Tanpa Callsign')
            ->assertDontSee('WA Nama')
            ->assertDontSee('CS INA - Naela')
            ->assertDontSee('Orang Lain')
            ->assertSee('DurianPay')
            ->assertSee('Trust GlobalPay')
            ->assertSee('E-Wallet')
            ->assertSee('KITATRUST');
    }
}
