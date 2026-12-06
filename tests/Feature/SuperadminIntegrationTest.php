<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SuperadminIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): User
    {
        return User::query()->where('role', 'superadmin')->firstOrFail();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['services.co_paygrid' => ['url' => 'http://127.0.0.1:8787', 'token' => 'status-token']]);
    }

    public function test_page_shows_a_card_for_each_bot(): void
    {
        $this->actingAs($this->superadmin())
            ->get('/superadmin/integrations')
            ->assertOk()
            ->assertSee('Integrasi')
            ->assertSee('data-bot="co"', false)
            ->assertSee('data-bot="data"', false);
    }

    public function test_status_turns_qr_codes_into_images_and_sends_the_token(): void
    {
        Http::fake(['127.0.0.1:8787/status' => Http::response([
            'co' => ['state' => 'qr', 'qr' => '2@abc,def', 'phone' => null, 'groups' => [], 'configured_group' => null],
            'data' => ['state' => 'connected', 'qr' => null, 'phone' => '62811', 'groups' => [['id' => '120@g.us', 'name' => 'Tim']], 'configured_group' => '120@g.us'],
        ])]);

        $response = $this->actingAs($this->superadmin())->getJson('/superadmin/integrations/status')->assertOk();

        $response->assertJsonPath('online', true)
            ->assertJsonPath('co.state', 'qr')
            ->assertJsonPath('data.phone', '62811')
            ->assertJsonPath('data.qr_image', null)
            ->assertJsonPath('data.groups.0.id', '120@g.us')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('data:image/png;base64,', $response->json('co.qr_image'));
        // The raw QR text stays on the server side of this endpoint.
        $this->assertArrayNotHasKey('qr', $response->json('co'));
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer status-token'));
    }

    public function test_a_stopped_service_is_reported_as_offline(): void
    {
        Http::fake(fn () => throw new ConnectionException('refused'));

        $this->actingAs($this->superadmin())
            ->getJson('/superadmin/integrations/status')
            ->assertOk()
            ->assertExactJson(['online' => false]);
    }

    public function test_a_rejected_token_is_reported_as_offline(): void
    {
        Http::fake(['127.0.0.1:8787/status' => Http::response('', 401)]);

        $this->actingAs($this->superadmin())
            ->getJson('/superadmin/integrations/status')
            ->assertExactJson(['online' => false]);
    }

    public function test_only_superadmin_can_see_the_qr_codes(): void
    {
        Http::fake();
        $ma = User::query()->where('role', 'ma')->firstOrFail();

        $this->actingAs($ma)->get('/superadmin/integrations')->assertForbidden();
        $this->actingAs($ma)->getJson('/superadmin/integrations/status')->assertForbidden();
        Http::assertNothingSent();
    }
}
