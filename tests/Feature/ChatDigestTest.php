<?php

namespace Tests\Feature;

use App\Services\BotTele\BotTime;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class ChatDigestTest extends TestCase
{
    use UsesBotTeleDatabase;

    private function log(int $chat, string $title, string $text, $at, int $id): void
    {
        DB::connection('bottele')->table('bot_chat_log')->insert([
            'chat_id' => $chat, 'chat_title' => $title, 'message_id' => $id, 'name' => 'Andi', 'username' => 'andi',
            'text' => $text, 'has_photo' => 0, 'created_at' => $at,
        ]);
    }

    public function test_it_refuses_a_missing_or_wrong_token(): void
    {
        config(['services.saldo_reports.token' => 'co-secret']);

        $this->getJson('/api/chat-digest')->assertUnauthorized();
        $this->getJson('/api/chat-digest', ['Authorization' => 'Bearer nope'])->assertUnauthorized();

        config(['services.saldo_reports.token' => '']);
        $this->getJson('/api/chat-digest', ['Authorization' => 'Bearer '])->assertUnauthorized();
    }

    public function test_it_groups_the_latest_messages_by_group_in_jakarta_time(): void
    {
        config(['services.saldo_reports.token' => 'co-secret']);
        // The bot stores Jakarta wall-clock time, so that is what the digest shows as it is.
        $this->log(-1, 'Toko A', 'saldo belum masuk', BotTime::now()->subHours(2)->setTime(10, 5), 1);
        $this->log(-1, 'Toko A', 'sudah kak', BotTime::now()->subHours(2)->setTime(10, 6), 2);
        $this->log(-2, 'Toko B', 'tes', BotTime::now()->subHour(), 3);
        $this->log(-1, 'Toko A', 'terlalu lama', BotTime::now()->subHours(30), 4);

        $json = $this->getJson('/api/chat-digest?hours=24', ['Authorization' => 'Bearer co-secret'])->assertOk()->json();

        $this->assertCount(2, $json['groups']);
        $a = collect($json['groups'])->firstWhere('title', 'Toko A');
        $this->assertSame(['saldo belum masuk', 'sudah kak'], array_column($a['messages'], 'text'));
        $this->assertSame('10:05',$a['messages'][0]['time']);
    }

    public function test_it_marks_our_own_people_apart_from_the_merchants(): void
    {
        config(['services.saldo_reports.token' => 'co-secret', 'bottele.team_user_ids' => ['77'], 'bottele.team_usernames' => ['@Boss']]);
        \App\Models\BotPersonnel::create(['name' => 'Karim', 'department' => 'tech', 'position' => 'Tech', 'telegram_username' => 'ts_karim', 'status' => 'active']);
        $at = BotTime::now()->subHour();
        foreach ([['merchant', 1, 'toko'], ['ts_Karim', 2, 'x'], ['boss', 3, 'y'], ['other', 77, 'z']] as $i => [$username, $userId, $name]) {
            DB::connection('bottele')->table('bot_chat_log')->insert([
                'chat_id' => -1, 'chat_title' => 'G', 'message_id' => $i + 1, 'user_id' => $userId, 'name' => $name, 'username' => $username,
                'text' => 'hi', 'has_photo' => 0, 'created_at' => $at,
            ]);
        }

        $json = $this->getJson('/api/chat-digest', ['Authorization' => 'Bearer co-secret'])->assertOk()->json();

        $this->assertSame([false, true, true, true], array_column($json['groups'][0]['messages'], 'team'));
    }
}
