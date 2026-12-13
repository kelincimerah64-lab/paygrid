<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesBotTeleDatabase;
use Tests\TestCase;

class UserSummaryTest extends TestCase
{
    use RefreshDatabase;
    use UsesBotTeleDatabase;

    private function summaryUser(string $role = 'user_summary'): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function log(int $chat, string $title, string $text, int $id): void
    {
        DB::connection('bottele')->table('bot_chat_log')->insert([
            'chat_id' => $chat, 'chat_title' => $title, 'message_id' => $id, 'name' => 'Andi', 'username' => 'andi',
            'text' => $text, 'has_photo' => 0, 'created_at' => now()->subHour(),
        ]);
    }

    public function test_only_the_summary_role_and_superadmin_open_the_page(): void
    {
        $this->actingAs($this->summaryUser())->get('/ringkasan')->assertOk()->assertSee('Tanya Isi Grup');
        $this->actingAs($this->summaryUser('superadmin'))->get('/ringkasan')->assertOk();
        $this->actingAs($this->summaryUser('cs'))->get('/ringkasan')->assertForbidden();
    }

    public function test_only_the_named_ma_account_opens_the_page_and_sees_it_in_its_menu(): void
    {
        $michael = User::factory()->create(['role' => 'ma', 'username' => 'michael']);
        $other = User::factory()->create(['role' => 'ma', 'username' => 'trustglobalpay']);

        // Nobody is named yet: no MA gets in, and the MA menu has no such item.
        $this->actingAs($michael)->get('/ringkasan')->assertForbidden();

        config(['services.user_summary.ma_usernames' => ' Michael ']);
        $this->actingAs($michael)->get('/ringkasan')->assertOk()->assertSee('Tanya Isi Grup')->assertSee('Overview');
        $this->actingAs($michael)->postJson('/ringkasan/tanya', ['question' => ''])->assertStatus(422);
        $this->actingAs($other)->get('/ringkasan')->assertForbidden();
        $this->actingAs($other)->postJson('/ringkasan/tanya', ['question' => 'halo'])->assertForbidden();
        $this->actingAs($other)->get('/ma')->assertOk()->assertDontSee('Tanya Isi Grup');
    }

    public function test_the_question_is_answered_from_the_chats_of_the_named_group_only(): void
    {
        config(['services.llm' => ['base_url' => 'http://llm.test/v1', 'api_key' => 'k', 'model' => 'm']]);
        Http::fake(['llm.test/*' => Http::response(['choices' => [['message' => ['content' => '<think>x</think>Toko A bahas saldo.']]]])]);
        $this->log(-1, 'Toko A', 'saldo belum masuk', 1);
        $this->log(-2, 'Toko B', 'rahasia toko lain', 2);

        $this->actingAs($this->summaryUser())
            ->postJson('/ringkasan/tanya', ['question' => 'apa topik grup Toko A?', 'history' => [['role' => 'user', 'content' => 'hai'], ['role' => 'assistant', 'content' => 'halo']]])
            ->assertOk()->assertJson(['answer' => 'Toko A bahas saldo.']);

        Http::assertSent(function ($request) {
            $system = $request['messages'][0]['content'];

            return str_contains($system, 'saldo belum masuk') && ! str_contains($system, 'rahasia toko lain')
                && count($request['messages']) === 4 && $request['messages'][3]['content'] === 'apa topik grup Toko A?';
        });
    }

    public function test_the_page_lists_the_groups_and_the_picked_group_is_the_only_one_read(): void
    {
        config(['services.llm' => ['base_url' => 'http://llm.test/v1', 'api_key' => 'k', 'model' => 'm']]);
        Http::fake(['llm.test/*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);
        $this->log(-1, 'Toko A', 'saldo belum masuk', 1);
        $this->log(-2, 'Toko B', 'rahasia toko lain', 2);

        $this->actingAs($this->summaryUser())->get('/ringkasan')->assertOk()->assertSee('Toko A')->assertSee('Toko B');
        $this->actingAs($this->summaryUser())->postJson('/ringkasan/tanya', ['question' => 'ada apa?', 'group' => '-1'])->assertOk();

        Http::assertSent(fn ($request) => str_contains($request['messages'][0]['content'], 'saldo belum masuk') && ! str_contains($request['messages'][0]['content'], 'rahasia toko lain'));
    }

    public function test_the_markdown_answer_is_shown_as_html_and_raw_html_in_it_is_dropped(): void
    {
        config(['services.llm' => ['base_url' => 'http://llm.test/v1', 'api_key' => 'k', 'model' => 'm']]);
        Http::fake(['llm.test/*' => Http::response(['choices' => [['message' => ['content' => "## Topik\n\n- **Saldo** belum masuk\n\n<script>alert(1)</script>\n\n[x](javascript:alert(1))"]]]])]);

        $json = $this->actingAs($this->summaryUser())->postJson('/ringkasan/tanya', ['question' => 'ada apa?'])->assertOk()->json();

        $this->assertStringContainsString('<h2>Topik</h2>', $json['html']);
        $this->assertStringContainsString('<strong>Saldo</strong>', $json['html']);
        $this->assertStringNotContainsString('<script', $json['html']);
        $this->assertStringNotContainsString('javascript:', $json['html']);
        $this->assertStringContainsString('## Topik', $json['answer']);
    }

    public function test_a_model_failure_is_a_plain_error_not_a_crash(): void
    {
        config(['services.llm' => ['base_url' => 'http://llm.test/v1', 'api_key' => 'k', 'model' => 'm']]);
        Http::fake(['llm.test/*' => Http::response('', 503)]);

        $this->actingAs($this->summaryUser())->postJson('/ringkasan/tanya', ['question' => 'halo'])
            ->assertStatus(502)->assertJsonPath('error', 'AI sedang tidak bisa dihubungi. Coba lagi sebentar lagi.');
    }

    public function test_without_any_saved_chat_the_model_is_told_so(): void
    {
        config(['services.llm' => ['base_url' => 'http://llm.test/v1', 'api_key' => 'k', 'model' => 'm']]);
        Http::fake(['llm.test/*' => Http::response(['choices' => [['message' => ['content' => 'Belum ada data.']]]])]);

        $this->actingAs($this->summaryUser())->postJson('/ringkasan/tanya', ['question' => 'ada apa?'])->assertOk();

        Http::assertSent(fn ($request) => str_contains($request['messages'][0]['content'], 'Belum ada obrolan grup'));
    }
}
