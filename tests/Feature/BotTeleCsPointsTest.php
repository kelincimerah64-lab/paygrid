<?php

namespace Tests\Feature;

use App\Services\BotTele\CsPoints;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class BotTeleCsPointsTest extends TestCase
{
    use UsesBotTeleDatabase;

    private const GROUP = -1004430917316;

    private const CS = 801;

    private const OTHER_CS = 802;

    private const MERCHANT = 901;

    private const NAMES = [self::CS => 'Resha Wijaya', self::OTHER_CS => 'Alex Wijaya'];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-09 09:00:00', 'Asia/Jakarta'));
        config(['bottele.cs_user_ids' => [(string) self::CS, (string) self::OTHER_CS, '803']]);
    }

    private function deliver(array $update): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'hook-secret')->postJson('/api/bottele/webhook', $update)->assertOk();
    }

    private function say(int $userId, int $messageId = 100, string $chatType = 'supergroup'): void
    {
        $this->deliver(['message' => [
            'message_id' => $messageId,
            'chat' => ['id' => self::GROUP, 'type' => $chatType, 'title' => 'Toko'],
            'from' => ['id' => $userId, 'first_name' => self::NAMES[$userId] ?? 'Andi Toko'],
            'text' => 'baik, sudah kami cek',
        ]]);
    }

    private function react(?int $userId, array $new = [['type' => 'emoji', 'emoji' => '❤']], int $messageId = 100): void
    {
        $this->deliver(['message_reaction' => array_filter([
            'chat' => ['id' => self::GROUP, 'type' => 'supergroup'],
            'message_id' => $messageId,
            'user' => $userId ? ['id' => $userId, 'first_name' => self::NAMES[$userId] ?? 'Andi Toko'] : null,
            'date' => 1,
            'old_reaction' => [],
        ]) + ['new_reaction' => $new]]);
    }

    private function points(): int
    {
        return DB::connection('bottele')->table('bot_cs_points')->count();
    }

    public function test_cs_is_whoever_is_in_the_id_list_whatever_their_name(): void
    {
        $this->assertTrue(CsPoints::isCs(self::CS));
        $this->assertTrue(CsPoints::isCs((string) self::OTHER_CS));
        $this->assertFalse(CsPoints::isCs(self::MERCHANT));

        // A merchant calling themselves "CS" earns nothing and still gives points.
        $this->deliver(['message' => ['message_id' => 50, 'chat' => ['id' => self::GROUP, 'type' => 'supergroup', 'title' => 'Toko'], 'from' => ['id' => self::MERCHANT, 'first_name' => 'CS Toko'], 'text' => 'halo']]);
        $this->assertSame(0, DB::connection('bottele')->table('bot_cs_messages')->count());
    }

    public function test_a_merchant_reaction_gives_the_cs_one_point(): void
    {
        $this->say(self::CS);
        $this->react(self::MERCHANT);

        $this->assertSame(1, $this->points());
        $this->assertSame(self::CS, (int) DB::connection('bottele')->table('bot_cs_points')->value('cs_user_id'));
    }

    public function test_any_emoji_counts_but_one_person_gives_a_message_one_point(): void
    {
        $this->say(self::CS);
        $this->react(self::MERCHANT, [['type' => 'emoji', 'emoji' => '😂'], ['type' => 'emoji', 'emoji' => '🔥']]);
        $this->react(self::MERCHANT, [['type' => 'custom_emoji', 'custom_emoji_id' => '5']]);
        $this->assertSame(1, $this->points());

        $this->react(self::MERCHANT + 1);
        $this->assertSame(2, $this->points());
    }

    public function test_removing_the_reaction_removes_the_point(): void
    {
        $this->say(self::CS);
        $this->react(self::MERCHANT);
        $this->react(self::MERCHANT, []);

        $this->assertSame(0, $this->points());
    }

    public function test_reactions_from_cs_or_anonymous_admins_give_no_point(): void
    {
        $this->say(self::CS);
        $this->react(self::CS);
        $this->react(self::OTHER_CS);
        $this->react(null);

        $this->assertSame(0, $this->points());
    }

    public function test_only_group_messages_from_cs_can_earn_points(): void
    {
        $this->say(self::MERCHANT, 100);
        $this->say(self::CS, 101, 'private');
        $this->react(self::MERCHANT + 1, messageId: 100);
        $this->react(self::MERCHANT + 1, messageId: 101);
        // Sent before the feature was active, so the author is unknown.
        $this->react(self::MERCHANT + 1, messageId: 99);

        $this->assertSame(0, $this->points());
        $this->assertSame(0, DB::connection('bottele')->table('bot_cs_messages')->count());
    }

    public function test_recap_covers_last_monday_to_sunday_and_lists_every_cs(): void
    {
        config(['bottele.cs_points_report_chat_ids' => ['555', '556']]);
        $this->say(self::CS, 1);
        $this->say(self::OTHER_CS, 2);
        $point = fn (int $messageId, string $at) => DB::connection('bottele')->table('bot_cs_points')->insert([
            'chat_id' => self::GROUP, 'message_id' => $messageId, 'reactor_user_id' => self::MERCHANT, 'cs_user_id' => self::CS, 'created_at' => $at,
        ]);
        $point(1, '2026-11-01 23:59:59'); // the week before
        $point(2, '2026-11-02 00:00:00');
        $point(3, '2026-11-08 23:59:59');
        $point(4, '2026-11-09 00:00:00'); // this week

        $this->artisan('bottele:cs-points-recap')->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            return str_ends_with($request->url(), '/sendMessage')
                && $request['chat_id'] === '555'
                && str_contains($request['text'], '02/11 – 08/11/2026')
                && str_contains($request['text'], '1. Resha Wijaya : <b>2</b> poin')
                && str_contains($request['text'], 'Alex Wijaya : <b>0</b> poin')
                && str_contains($request['text'], 'ID 803 : <b>0</b> poin');
        });
    }

    public function test_recap_stays_off_without_a_report_chat(): void
    {
        config(['bottele.cs_points_report_chat_ids' => []]);

        $this->artisan('bottele:cs-points-recap')->assertSuccessful();

        Http::assertNothingSent();
    }
}
