<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\SystemRole;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private function start(): array
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $response = $this->postJson('/api/auth/mobile/start', [
            'challenge' => $challenge, 'device_name' => 'Test phone',
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        return [$response->json('id'), $verifier];
    }

    private function login(User $user): string
    {
        [$id, $verifier] = $this->start();
        $this->post('/mobile/authorize/'.$id, ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->assertSee('Signed in.');
        $this->assertGuest();

        return $this->postJson('/api/auth/mobile/exchange', compact('id', 'verifier'))
            ->assertOk()->assertJsonPath('user.email', $user->email)->json('token');
    }

    public function test_mobile_platform_completion_uses_fixed_deep_link()
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $response = $this->postJson('/api/auth/mobile/start', [
            'challenge' => $challenge,
            'device_name' => 'Test iPhone',
            'platform' => 'ios',
        ]);
        $response->assertOk();
        $id = $response->json('id');
        $this->assertDatabaseHas('mobile_auth_requests', ['id' => $id, 'platform' => 'ios']);

        $user = User::factory()->create();
        $this->post('/mobile/authorize/'.$id, ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertSee('planify://auth/complete?id=');
    }

    public function test_mobile_platform_must_be_allowlisted()
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $this->postJson('/api/auth/mobile/start', [
            'challenge' => $challenge,
            'device_name' => 'Malicious phone',
            'platform' => 'https://attacker.example',
        ])->assertUnprocessable();
    }

    public function test_browser_login_creates_hashed_device_session_without_changing_browser_login()
    {
        $user = User::factory()->create();
        $token = $this->login($user);
        $this->assertStringStartsWith('pm_', $token);
        $this->assertDatabaseHas('mobile_tokens', ['token_hash' => hash('sha256', $token)]);
        $this->assertDatabaseMissing('mobile_tokens', ['token_hash' => $token]);
        $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.email', $user->email);
        $this->assertNull($user->fresh()->api_key);
    }

    public function test_exchange_requires_verifier_approval_expiry_and_is_single_use()
    {
        $user = User::factory()->create();
        [$id, $verifier] = $this->start();
        $this->postJson('/api/auth/mobile/exchange', compact('id', 'verifier'))->assertStatus(202);
        $this->postJson('/api/auth/mobile/exchange', ['id' => $id, 'verifier' => Str::random(64)])->assertUnauthorized();
        $this->post('/mobile/authorize/'.$id, ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors();
        $this->assertDatabaseHas('mobile_auth_requests', ['id' => $id, 'user_id' => null]);
        $this->post('/mobile/authorize/'.$id, ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->postJson('/api/auth/mobile/exchange', compact('id', 'verifier'))->assertOk();
        $this->postJson('/api/auth/mobile/exchange', compact('id', 'verifier'))->assertUnauthorized();
        [$id, $verifier] = $this->start();
        $this->travel(11)->minutes();
        $this->postJson('/api/auth/mobile/exchange', compact('id', 'verifier'))->assertUnauthorized();
    }

    public function test_logout_revokes_only_current_device_and_preserves_api_key()
    {
        $user = User::factory()->create(['api_key' => Str::random(40)]);
        $first = $this->login($user);
        $second = $this->login($user);
        $this->withToken($first)->postJson('/api/auth/logout')->assertNoContent();
        $this->withToken($first)->getJson('/api/auth/me')->assertUnauthorized();
        $this->withToken($second)->getJson('/api/auth/me')->assertOk();
        $this->withHeaders(['Authorization' => '', 'X-API-Key' => $user->api_key])
            ->getJson('/api/auth/me')->assertOk();
    }

    public function test_password_changes_expiration_and_inactive_accounts_invalidate_sessions()
    {
        $user = User::factory()->create();
        $user->systemRoles()->sync([SystemRole::where('slug', 'viewer')->sole()->id]);
        app(AuthorizationService::class)->forgetUserPermissions($user);
        $token = $this->login($user);
        $user->update(['password' => Hash::make('changed-password')]);
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
        $user->update(['password' => Hash::make('password')]);
        $token = $this->login($user);
        DB::table('mobile_tokens')->update(['expires_at' => now()->subMinute()]);
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
        $token = $this->login($user);
        $user->update(['status' => 'inactive']);
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
        [$id] = $this->start();
        $this->post('/mobile/authorize/'.$id, ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors();
    }

    public function test_mobile_scanner_retains_only_assigned_event_permissions()
    {
        $owner = User::factory()->create();
        $scanner = User::factory()->create();
        $scanner->systemRoles()->sync([SystemRole::where('slug', 'scanner')->sole()->id]);
        app(AuthorizationService::class)->forgetUserPermissions($scanner);
        $event = Event::factory()->create(['user_id' => $owner->id]);
        Event::factory()->create(['user_id' => $owner->id]);
        $event->scanners()->attach($scanner);
        $token = $this->login($scanner);
        $this->withToken($token)->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('permissions.resources_view', false)
            ->assertJsonPath('permissions.resources_manage', false)
            ->assertJsonPath('permissions.reports_view', false)
            ->assertJsonPath('permissions.tickets_scan', true);
        $this->withToken($token)->getJson('/api/events')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.permissions.can_scan', true)
            ->assertJsonPath('data.0.permissions.can_edit', false);
        $this->withToken($token)->getJson('/api/tickets')->assertForbidden();
        $event->scanners()->detach($scanner);
        $this->withToken($token)->getJson('/api/events')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_permissions_follow_current_role_for_api_keys()
    {
        $user = User::factory()->create(['api_key' => Str::random(40)]);
        $this->withHeader('X-API-Key', $user->api_key);
        $user->systemRoles()->sync([SystemRole::where('slug', 'viewer')->sole()->id]);
        app(AuthorizationService::class)->forgetUserPermissions($user);
        $this->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('permissions.resources_view', true)
            ->assertJsonPath('permissions.resources_manage', false)
            ->assertJsonPath('permissions.reports_view', false);

        $user->systemRoles()->sync([SystemRole::where('slug', 'admin')->sole()->id]);
        app(AuthorizationService::class)->forgetUserPermissions($user);
        $this->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('permissions.resources_view', true)
            ->assertJsonPath('permissions.resources_manage', true);
    }

    public function test_mobile_report_access_includes_users_who_own_events()
    {
        $user = User::factory()->create(['api_key' => Str::random(40)]);
        Event::factory()->create(['user_id' => $user->id]);

        $this->withHeader('X-API-Key', $user->api_key)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('permissions.reports_view', true);
    }

    public function test_oidc_state_is_required_and_only_configured_providers_are_offered()
    {
        [$id] = $this->start();
        $this->get('/mobile/authorize/'.$id)->assertOk()->assertDontSee('Continue with Google');
        $this->get('/mobile/authorize/'.$id.'/google')->assertNotFound();
        $this->get('/mobile/callback/google?state=wrong&code=wrong')->assertForbidden();
        $this->post('/mobile/callback/apple', ['state' => 'state', 'code' => 'code'])
            ->assertOk()->assertSee('Return from Apple');
        $this->withSession(['mobile_oidc' => [
            'id' => $id, 'provider' => 'apple', 'state' => 'state', 'expires_at' => time() + 600,
        ]])->post('/mobile/callback/apple', ['state' => 'state', 'error' => 'access_denied'])
            ->assertOk()->assertSee('access_denied');
        $this->get('/mobile/callback/apple?state=state&error=access_denied')
            ->assertRedirect('/mobile/authorize/'.$id)->assertSessionHasErrors('login');
        $this->get('/mobile/callback/apple?state=state&code=code')->assertForbidden();
    }

    public function test_mobile_sign_in_does_not_replace_an_existing_browser_account()
    {
        $administrator = User::factory()->create();
        $mobileUser = User::factory()->create();
        [$id] = $this->start();
        $this->actingAs($administrator)->post('/mobile/authorize/'.$id, [
            'email' => $mobileUser->email, 'password' => 'password',
        ])->assertOk();
        $this->assertAuthenticatedAs($administrator);
        $this->assertDatabaseHas('mobile_auth_requests', ['id' => $id, 'user_id' => $mobileUser->id]);
    }
}
