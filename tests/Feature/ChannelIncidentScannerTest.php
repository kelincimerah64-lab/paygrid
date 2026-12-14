<?php

namespace Tests\Feature;

use App\Models\ChannelIncident;
use App\Models\ChannelIncidentMessage;
use App\Models\PaygridSetting;
use App\Services\ChannelIncidentScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ChannelIncidentScannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // bottele is a separate, foreign connection this app only reads - its
        // schema isn't managed by this app's migrations, so the test builds
        // just the one table it needs directly.
        Schema::connection('bottele')->create('bot_chat_log', function ($table) {
            $table->id();
            $table->string('chat_id', 40);
            $table->string('chat_title')->nullable();
            $table->text('text')->nullable();
            $table->text('image_text')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::connection('bottele')->dropIfExists('bot_chat_log');
        parent::tearDown();
    }

    private function fakeLlmConfig(): void
    {
        config([
            'paygrid.assistant.llm_base_url' => 'https://llm.test',
            'paygrid.assistant.llm_api_key' => 'test-key',
            'paygrid.assistant.llm_model' => 'test-model',
        ]);
    }

    public function test_messages_reported_in_two_channels_at_once_are_merged_into_one_new_incident(): void
    {
        $this->fakeLlmConfig();

        DB::connection('bottele')->table('bot_chat_log')->insert([
            ['chat_id' => '12345', 'chat_title' => 'CS Telegram', 'text' => 'Topup toko A gagal', 'created_at' => now()],
            ['chat_id' => '6281234567890@g.us', 'chat_title' => 'CS Saldo WA', 'text' => 'Topup toko A juga gagal nih', 'created_at' => now()],
        ]);

        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['decisions' => [
                ['source_chat_log_id' => 1, 'urgency' => 'high', 'existing_incident_id' => null, 'new_incident_group' => 'topup-a', 'title' => 'Topup toko A gagal'],
                ['source_chat_log_id' => 2, 'urgency' => 'high', 'existing_incident_id' => null, 'new_incident_group' => 'topup-a', 'title' => 'Topup toko A gagal'],
            ]])]]],
        ])]);

        app(ChannelIncidentScanner::class)->scan();

        $this->assertSame(1, ChannelIncident::query()->count());
        $incident = ChannelIncident::first();
        $this->assertSame('high', $incident->urgency);
        $this->assertEqualsCanonicalizing(['telegram', 'whatsapp'], $incident->channels_seen);
        $this->assertSame(2, $incident->messages()->count());
        $this->assertSame('2', PaygridSetting::value('channel_incidents_last_chat_log_id', '0'));
    }

    public function test_a_later_message_is_attached_to_an_already_open_incident(): void
    {
        $this->fakeLlmConfig();

        $incident = ChannelIncident::create([
            'title' => 'Topup toko A gagal',
            'urgency' => 'low',
            'urgency_rank' => 1,
            'status' => 'open',
            'channels_seen' => ['telegram'],
            'first_seen_at' => now()->subMinutes(5),
            'last_seen_at' => now()->subMinutes(5),
        ]);

        DB::connection('bottele')->table('bot_chat_log')->insert([
            'chat_id' => '6281234567890@g.us', 'chat_title' => 'CS Saldo WA', 'text' => 'Topup toko A masih gagal', 'created_at' => now(),
        ]);

        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['decisions' => [
                ['source_chat_log_id' => 1, 'urgency' => 'critical', 'existing_incident_id' => $incident->id, 'new_incident_group' => null, 'title' => 'ignored'],
            ]])]]],
        ])]);

        app(ChannelIncidentScanner::class)->scan();

        $this->assertSame(1, ChannelIncident::query()->count());
        $this->assertSame('critical', $incident->fresh()->urgency);
        $this->assertEqualsCanonicalizing(['telegram', 'whatsapp'], $incident->fresh()->channels_seen);
        $this->assertSame(1, ChannelIncidentMessage::query()->count());
    }

    public function test_cursor_is_not_advanced_when_the_llm_call_fails(): void
    {
        $this->fakeLlmConfig();

        DB::connection('bottele')->table('bot_chat_log')->insert([
            'chat_id' => '12345', 'chat_title' => 'CS Telegram', 'text' => 'Topup toko A gagal', 'created_at' => now(),
        ]);

        Http::fake(['*' => Http::response([], 500)]);

        app(ChannelIncidentScanner::class)->scan();

        $this->assertSame(0, ChannelIncident::query()->count());
        $this->assertSame('0', PaygridSetting::value('channel_incidents_last_chat_log_id', '0'));
    }
}
