<?php

namespace Tests\Feature;

use App\Models\BotAttendance;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class BotTeleCsShiftTest extends TestCase
{
    use UsesBotTeleDatabase;

    private const GROUP = -1004430917316;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config(['bottele.cs_user_ids' => ['801', '802', '803', '804', '805', '806', '807']]);
    }

    private function at(string $time): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'Asia/Jakarta'));
    }

    private function send(int $userId, string $text, string $chatType = 'supergroup'): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'hook-secret')->postJson('/api/bottele/webhook', ['message' => [
            'message_id' => 10,
            'chat' => ['id' => $chatType === 'private' ? $userId : self::GROUP, 'type' => $chatType],
            'from' => ['id' => $userId, 'first_name' => 'Orang'.$userId],
            'text' => $text,
        ]])->assertOk();
    }

    /** @return list<string> */
    private function sent(): array
    {
        return Http::recorded()->map(fn (array $pair) => (string) $pair[0]['text'])->all();
    }

    private function tagged(string $command): string
    {
        $before = count($this->sent());
        $this->send(900, $command);

        return implode("\n", array_slice($this->sent(), $before));
    }

    public function test_botcs_tags_only_the_cs_who_checked_in_for_that_shift(): void
    {
        $this->at('2026-12-09 07:30:00'); // early, still shift 1
        $this->send(801, '/absen');
        $this->at('2026-12-09 09:00:00');
        $this->send(802, 'absen', 'private');
        $this->at('2026-12-09 14:30:00'); // early for shift 2
        $this->send(803, '/absen@PayGridBot');

        $first = $this->tagged('/botcs1');
        $this->assertStringContainsString('tg://user?id=801', $first);
        $this->assertStringContainsString('tg://user?id=802', $first);
        $this->assertStringNotContainsString('tg://user?id=803', $first);

        $this->at('2026-12-09 16:00:00');
        $this->assertStringContainsString('tg://user?id=803', $this->tagged('/botcs2'));
        // Shift 1 is over: nobody who went home is pinged.
        $this->assertStringNotContainsString('tg://user', $this->tagged('/botcs1'));
    }

    public function test_the_night_shift_runs_across_midnight_and_yesterday_does_not_count(): void
    {
        $this->at('2026-12-09 23:05:00');
        $this->send(801, '/absen');

        $this->at('2026-12-10 03:00:00');
        $this->assertStringContainsString('tg://user?id=801', $this->tagged('/botcs3'));

        $this->at('2026-12-10 23:30:00');
        $this->assertStringContainsString('belum ada', $this->tagged('/botcs3'));
    }

    public function test_more_than_five_cs_are_split_so_telegram_notifies_all_of_them(): void
    {
        $this->at('2026-12-09 08:00:00');
        foreach (range(801, 807) as $id) {
            $this->send($id, '/absen');
        }
        $before = count($this->sent());
        $this->send(900, '/botcs1');

        $messages = array_slice($this->sent(), $before);
        $this->assertCount(2, $messages);
        $this->assertSame(5, substr_count($messages[0], 'tg://user'));
        $this->assertSame(2, substr_count($messages[1], 'tg://user'));
    }

    public function test_a_cs_check_in_never_makes_them_a_technician(): void
    {
        $this->at('2026-12-09 08:00:00');
        $this->send(801, 'absen', 'private');

        $this->assertSame(0, BotAttendance::query()->count());
        $this->assertSame(1, DB::connection('bottele')->table('bot_cs_attendances')->count());

        // Someone who is not CS keeps the technician check-in, and nothing happens in a group.
        $this->send(950, 'absen', 'private');
        $this->send(951, '/absen');
        $this->assertSame([950], BotAttendance::query()->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        Http::assertNotSent(fn (Request $request) => str_contains((string) $request['text'], 'Orang951'));
    }
}
