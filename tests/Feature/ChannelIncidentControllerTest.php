<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ChannelIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChannelIncidentControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unapproved_account_cannot_see_the_incident_feed(): void
    {
        $user = User::query()->create(['name' => 'Agent', 'email' => 'agent@paygrid.local', 'role' => 'agent', 'password' => 'secret']);

        $this->actingAs($user)->get('/channel-incidents')->assertForbidden();
    }

    public function test_superadmin_can_see_and_resolve_an_incident(): void
    {
        $superadmin = User::query()->create(['name' => 'Super', 'email' => 'super@paygrid.local', 'role' => 'superadmin', 'password' => 'secret']);
        $incident = ChannelIncident::create([
            'title' => 'Topup toko A gagal',
            'urgency' => 'high',
            'urgency_rank' => 3,
            'status' => 'open',
            'channels_seen' => ['telegram', 'whatsapp'],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->actingAs($superadmin)->get('/channel-incidents')->assertOk()->assertSee('Topup toko A gagal');

        $this->actingAs($superadmin)
            ->post(route('channel-incidents.resolve', $incident))
            ->assertRedirect();

        $this->assertSame('resolved', $incident->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'channel_incidents.resolved')->exists());
    }

    public function test_an_allowlisted_ma_username_can_also_see_the_feed(): void
    {
        config(['services.channel_incidents.allowed_usernames' => ['michael']]);
        $ma = User::query()->create(['name' => 'Michael', 'email' => 'michael-feed@paygrid.local', 'username' => 'michael', 'role' => 'ma', 'password' => 'secret']);

        $this->actingAs($ma)->get('/channel-incidents')->assertOk();
    }
}
