<?php

namespace Tests\Feature;

use App\Models\BotPersonnel;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class BotTeleShiftReportTest extends TestCase
{
    use UsesBotTeleDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config(['bottele.shift_report_chat_ids' => ['555'], 'bottele.cs_shift_starts' => ['08:00', '15:00', '23:00']]);
        BotPersonnel::create(['name' => 'Alex', 'callsign' => 'Alex W', 'department' => 'cs', 'position' => 'CS Staff', 'telegram_user_id' => '801', 'shift' => 1, 'status' => 'active']);
        BotPersonnel::create(['name' => 'Olive', 'callsign' => 'Olive W', 'department' => 'cs', 'position' => 'CS Staff', 'telegram_user_id' => '802', 'shift' => 1, 'status' => 'active']);
        BotPersonnel::create(['name' => 'Joshua', 'callsign' => 'Joshua W', 'department' => 'cs', 'position' => 'CS Staff', 'telegram_user_id' => '803', 'shift' => 2, 'status' => 'active']);
    }

    private function say(int $chat, ?int $userId, string $at, string $name = 'Andi'): void
    {
        static $id = 0;
        DB::connection('bottele')->table('bot_chat_log')->insert([
            'chat_id' => $chat, 'chat_title' => 'G'.$chat, 'message_id' => ++$id, 'user_id' => $userId, 'name' => $name,
            'username' => null, 'text' => 'hi', 'has_photo' => 0, 'created_at' => $at,
        ]);
    }

    public function test_it_counts_each_person_replies_in_groups_with_a_merchant_during_the_shift(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 15:00:20', 'Asia/Jakarta'));
        $this->say(-1, 900, '2026-12-16 09:00:00');            // merchant
        $this->say(-1, 801, '2026-12-16 09:05:00');            // Alex replies twice
        $this->say(-1, 801, '2026-12-16 09:06:00');
        $this->say(-2, 801, '2026-12-16 10:00:00');            // no merchant in this group: not counted
        $this->say(-1, 801, '2026-12-16 15:00:00');            // after the shift
        $this->say(-1, 801, '2026-12-16 07:59:59');            // before the shift
        $this->say(-3, 900, '2026-12-16 11:00:00');
        $this->say(-3, 804, '2026-12-16 11:01:00', 'Karim'); // someone of ours not on the page
        config(['bottele.team_user_ids' => ['804']]);
        DB::connection('bottele')->table('bot_chat_log')->insert([ // a WhatsApp group is left out
            'chat_id' => '1203@g.us', 'chat_title' => 'WA', 'message_id' => 99, 'user_id' => null, 'name' => 'Gordon', 'text' => 'hi', 'has_photo' => 0, 'created_at' => '2026-12-16 09:10:00',
        ]);

        $this->artisan('bottele:shift-report')->assertSuccessful();

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === '555'
            && str_contains($r['text'], 'LAPORAN SHIFT 1')
            && str_contains($r['text'], '08:00 - 15:00, 16/12/2026')
            && str_contains($r['text'], 'Pesan merchant: 2 di 2 grup')
            && str_contains($r['text'], 'Respons tim: <b>3</b>')
            && str_contains($r['text'], '1. Alex W : <b>2</b>')
            && str_contains($r['text'], 'Karim : <b>1</b>')
            && str_contains($r['text'], 'Olive W : <b>0</b>')
            && ! str_contains($r['text'], 'Joshua'));
    }

    public function test_it_stays_quiet_when_no_shift_ends_this_minute_or_nobody_is_listed(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00', 'Asia/Jakarta'));
        $this->artisan('bottele:shift-report')->assertSuccessful();

        config(['bottele.shift_report_chat_ids' => []]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 15:00:00', 'Asia/Jakarta'));
        $this->artisan('bottele:shift-report')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_the_shift_option_reports_the_latest_finished_run_of_that_shift(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 10:00:00', 'Asia/Jakarta'));
        $this->say(-1, 900, '2026-12-15 23:30:00');
        $this->say(-1, 803, '2026-12-15 23:40:00');

        $this->artisan('bottele:shift-report', ['--shift' => 3])->assertSuccessful();

        Http::assertSent(fn (Request $r): bool => str_contains($r['text'], 'LAPORAN SHIFT 3')
            && str_contains($r['text'], '23:00 - 08:00, 15/12/2026')
            && str_contains($r['text'], 'Joshua W : <b>1</b>'));
    }
}
