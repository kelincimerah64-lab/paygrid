<?php

namespace Tests\Feature;

use App\Models\BalanceReport;
use App\Models\BalanceReportLine;
use App\Models\BotPersonnel;
use App\Models\User;
use App\Services\BotTele\CsShiftFlow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class BalanceReportTest extends TestCase
{
    use RefreshDatabase;
    use UsesBotTeleDatabase;

    private function report(array $overrides = []): array
    {
        return $overrides + [
            'message_id' => 'false_120@g.us_ABC_1@lid',
            'reported_at' => '2026-12-09T14:14:00+07:00',
            'reporter_name' => 'Michael Learns',
            'reporter_phone' => '14846387918',
            'lines' => [['account' => 'Nobu E-wallet', 'amount' => 4665659], ['account' => 'Durpay', 'amount' => 70608]],
        ];
    }

    private function csPusat(): User
    {
        return User::factory()->create(['role' => 'cs_pusat', 'is_active' => true]);
    }

    public function test_a_report_needs_the_token_and_is_stored_once_even_when_sent_twice(): void
    {
        config(['services.saldo_reports.token' => 'co-secret']);

        $this->postJson('/api/saldo-reports', $this->report())->assertUnauthorized();
        $this->withHeader('Authorization', 'Bearer wrong')->postJson('/api/saldo-reports', $this->report())->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer co-secret')->postJson('/api/saldo-reports', $this->report())->assertOk();
        $this->withHeader('Authorization', 'Bearer co-secret')->postJson('/api/saldo-reports', $this->report(['lines' => [['account' => 'Durpay', 'amount' => 99]]]))->assertOk();

        $this->assertSame(2, BalanceReportLine::query()->count());
        $this->assertSame(99, BalanceReportLine::query()->where('account', 'Durpay')->value('amount'));
    }

    public function test_the_time_written_in_the_report_is_the_time_the_page_shows(): void
    {
        config(['services.saldo_reports.token' => 'co-secret']);

        // Sent as Jakarta time, the way Co PayGrid sends it: the page must show 16:20, not 16:20 plus seven hours.
        $this->withHeader('Authorization', 'Bearer co-secret')->postJson('/api/saldo-reports', $this->report(['reported_at' => '2026-12-10T16:20:00+07:00']))->assertOk();

        $page = $this->actingAs($this->csPusat())->get(route('center-support.balance-report', ['date' => '2026-12-10']));
        $page->assertOk()->assertSee('10/12/2026')->assertSee('16:20')->assertDontSee('23:20');
        $this->get(route('center-support.balance-report', ['date' => '2026-12-09']))->assertDontSee('16:20');
    }

    public function test_service_status_remarks_and_pic_are_stored_and_shown_on_the_page(): void
    {
        config(['services.saldo_reports.token' => 'co-secret']);
        $at = CarbonImmutable::parse('2026-12-10 12:05:00', 'Asia/Jakarta')->toIso8601String();
        $payload = $this->report(['reported_at' => $at, 'services' => [['name' => 'WD Jalur Durpay', 'status' => 'AMAN']], 'remarks' => 'OVO gangguan', 'pic' => 'Resa Wijaya @27115489173932']);

        $this->withHeader('Authorization', 'Bearer co-secret')->postJson('/api/saldo-reports', $payload)->assertOk();
        // Sent again with an edit: still one row, with the new text.
        $this->withHeader('Authorization', 'Bearer co-secret')->postJson('/api/saldo-reports', array_merge($payload, ['remarks' => 'OVO normal']))->assertOk();
        $this->withHeader('Authorization', 'Bearer co-secret')->postJson('/api/saldo-reports', $this->report(['message_id' => 'old-format']))->assertOk();

        $this->assertSame(2, BalanceReport::query()->count());
        $this->actingAs($this->csPusat())->get(route('center-support.balance-report', ['date' => '2026-12-10']))
            ->assertOk()->assertDontSee('WD DurianPay');
        // Service status, notes and PIC sit in the second tab; a raw WhatsApp tag id is hidden.
        $this->get(route('center-support.balance-report', ['date' => '2026-12-10', 'tab' => 'status']))
            ->assertOk()->assertSeeInOrder(['WD DurianPay', 'AMAN'])->assertSee('OVO normal')->assertDontSee('PIC CS')->assertDontSee('27115489173932');
    }

    public function test_a_blank_token_in_the_config_lets_nobody_in(): void
    {
        config(['services.saldo_reports.token' => '']);

        $this->postJson('/api/saldo-reports', $this->report())->assertUnauthorized();
    }

    public function test_the_page_shows_a_table_of_the_chosen_day_with_report_time_and_reporter(): void
    {
        BotPersonnel::query()->create(['name' => 'Nama Lengkap', 'callsign' => 'Michael Learns', 'department' => 'cs', 'phone' => '14846387918']);
        BalanceReportLine::query()->create(['message_id' => 'a', 'account' => 'Nobu E-wallet', 'amount' => 4665659, 'reported_at' => '2026-12-09 14:14:00', 'reporter_name' => 'Michael Learns', 'reporter_phone' => '14846387918']);
        BalanceReportLine::query()->create(['message_id' => 'b', 'account' => 'Durpay', 'amount' => 70608, 'reported_at' => '2026-12-08 09:00:00']);
        $this->actingAs($this->csPusat());
        $zone = config('app.timezone');
        $at = CarbonImmutable::parse('2026-12-09 14:14:00', 'Asia/Jakarta')->timezone($zone)->format('Y-m-d H:i:s');
        BalanceReportLine::query()->where('message_id', 'a')->update(['reported_at' => $at]);

        $this->get(route('center-support.balance-report', ['date' => '2026-12-09']))
            ->assertOk()
            ->assertSee('14:14')
            ->assertSee('Michael Learns')
            ->assertSee('4.665.659')
            ->assertDontSee('Durpay');
        $this->get(route('center-support.tickets'))->assertSee(route('center-support.balance-report'));
    }

    public function test_the_accounts_of_the_grouped_report_get_the_short_names_koh_michael_chose(): void
    {
        $at = CarbonImmutable::parse('2026-12-09 16:00:00', 'Asia/Jakarta')->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        foreach (['Kitatrust', 'HG Disburse', 'HG - Artageto', 'HG - Magnetopay', 'HG- Trustglobalpay'] as $i => $account) {
            BalanceReportLine::query()->create(['message_id' => 'g', 'account' => $account, 'amount' => 1000 + $i, 'reported_at' => $at]);
        }
        $this->actingAs($this->csPusat());

        $this->get(route('center-support.balance-report', ['date' => '2026-12-09']))
            ->assertOk()
            ->assertSeeInOrder(['KT', 'HG DIS', 'AG', 'MAG', 'TGP'])
            ->assertDontSee('KITATRUST')
            ->assertDontSee('HG DISBURSE');
    }

    public function test_the_columns_sit_under_inacash_and_billway_and_the_services_get_koh_michael_labels(): void
    {
        $at = CarbonImmutable::parse('2026-12-09 16:00:00', 'Asia/Jakarta')->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        // Billway account first on purpose: the Inacash columns still come first.
        foreach (['HG Disburse', 'Kitatrust', 'Durpay'] as $i => $account) {
            BalanceReportLine::query()->create(['message_id' => 'g', 'account' => $account, 'amount' => 1000 + $i, 'reported_at' => $at]);
        }
        BalanceReport::query()->create(['message_id' => 'g', 'services' => [
            ['name' => 'WD Jalur Nobu (inacash): BIFAST, RTOL, Ewallet', 'status' => 'AMAN'],
            ['name' => 'QRIS Nobu (Inacash)', 'status' => 'AMAN'],
            ['name' => 'WD Jalur Nobu (Billway): BIFAST, RTOL, Ewallet', 'status' => 'AMAN'],
            ['name' => 'QRIS Nobu (Billway)', 'status' => 'AMAN'],
        ]]);
        $this->actingAs($this->csPusat());

        $this->get(route('center-support.balance-report', ['date' => '2026-12-09']))
            ->assertOk()->assertSeeInOrder(['Inacash', 'Billway', 'KT', 'HG DIS', 'DurianPay']);
        $this->get(route('center-support.balance-report', ['date' => '2026-12-09', 'tab' => 'status']))
            ->assertOk()->assertSeeInOrder(['WDN INA', 'QRN INA', 'WDN BILL', 'QRN BILL']);
    }

    public function test_the_newest_report_of_the_day_is_on_top(): void
    {
        $this->actingAs($this->csPusat());
        $at = fn (string $time) => CarbonImmutable::parse("2026-12-09 {$time}", 'Asia/Jakarta')->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        BalanceReportLine::query()->create(['message_id' => 'early', 'account' => 'Durpay', 'amount' => 1, 'reported_at' => $at('08:05'), 'reporter_phone' => '6281', 'reporter_name' => 'WA Pagi']);
        BalanceReportLine::query()->create(['message_id' => 'late', 'account' => 'Durpay', 'amount' => 2, 'reported_at' => $at('18:40'), 'reporter_phone' => '6282', 'reporter_name' => 'WA Malam']);
        BotPersonnel::query()->create(['name' => 'Pagi Lengkap', 'callsign' => 'Pagi', 'department' => 'cs', 'phone' => '6281']);
        BotPersonnel::query()->create(['name' => 'Malam Lengkap', 'callsign' => 'Malam', 'department' => 'cs', 'phone' => '6282']);

        $this->get(route('center-support.balance-report', ['date' => '2026-12-09']))->assertSeeInOrder(['Malam', 'Pagi'])->assertSee('text-align:right', false);
    }

    public function test_other_roles_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'cs', 'is_active' => true]));

        $this->get(route('center-support.balance-report'))->assertForbidden();
    }

    public function test_the_shift_times_are_saved_from_the_website_and_used_by_the_bot(): void
    {
        $this->actingAs($this->csPusat());
        $this->assertSame(['08:00', '15:00', '23:00'], CsShiftFlow::starts());

        $this->post(route('center-support.bot-directory.shifts'), ['starts' => ['07:00', '14:30', '22:00'], 'targets' => [5, 7, 4]])->assertSessionHas('status');
        $this->assertSame(['07:00', '14:30', '22:00'], CsShiftFlow::starts());
        $this->assertSame([5, 7, 4], CsShiftFlow::targets());
        $this->get(route('center-support.personnel'))->assertSee('value="14:30"', false);

        $this->post(route('center-support.bot-directory.shifts'), ['starts' => ['07:00', '07:00', '22:00']])->assertSessionHasErrors();
        $this->post(route('center-support.bot-directory.shifts'), ['starts' => ['7am', '14:30', '22:00']])->assertSessionHasErrors();
        $this->assertSame(['07:00', '14:30', '22:00'], CsShiftFlow::starts());
    }
}
