<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MobileIdentityProvider;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileIdentityProviderTest extends TestCase
{
    use RefreshDatabase;

    public static function providers(): array
    {
        return [['oidc'], ['google'], ['apple']];
    }

    private function provider(string $provider, array $overrides = []): array
    {
        $issuer = 'https://identity.example.test';
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $details = openssl_pkey_get_details($key);
        $encode = fn ($value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $jwk = ['kty' => 'RSA', 'kid' => 'test-key', 'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e'])];
        $claims = array_merge([
            'iss' => $issuer, 'aud' => 'mobile-client', 'sub' => 'person-123',
            'iat' => time(), 'exp' => time() + 300, 'nonce' => 'nonce',
            'email' => 'member@example.test', 'email_verified' => true,
        ], $overrides);
        $token = JWT::encode($claims, $private, 'RS256', 'test-key');
        $appleKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($appleKey, $applePrivate);
        config(["mobile_auth.providers.$provider" => [
            'label' => $provider, 'issuer' => $issuer, 'client_id' => 'mobile-client',
            'client_secret' => 'test-secret', 'private_key' => $applePrivate,
            'team_id' => 'team', 'key_id' => 'key',
        ]]);
        Http::preventStrayRequests();
        Http::fake([
            $issuer.'/.well-known/openid-configuration' => Http::response([
                'issuer' => $issuer, 'authorization_endpoint' => $issuer.'/authorize',
                'token_endpoint' => $issuer.'/token', 'jwks_uri' => $issuer.'/keys',
                'token_endpoint_auth_methods_supported' => ['client_secret_post'],
            ]),
            $issuer.'/token' => Http::response(['id_token' => $token]),
            $issuer.'/keys' => Http::response(['keys' => [$jwk]]),
        ]);

        return ['nonce' => 'nonce', 'verifier' => 'verifier'];
    }

    #[DataProvider('providers')]
    public function test_provider_signs_in_existing_verified_account_and_retains_subject_binding(string $provider)
    {
        $flow = $this->provider($provider);
        $user = User::factory()->create(['email' => 'member@example.test']);
        DB::table('user_identities')->insert([
            'user_id' => $user->id,
            'provider' => $provider,
            'issuer' => 'https://identity.example.test',
            'subject' => 'person-123',
        ]);
        $service = app(MobileIdentityProvider::class);
        [$url] = $service->authorization($provider, 'https://planify.example.test/mobile/callback/'.$provider);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(
            match ($provider) {
                'google' => 'openid email profile',
                'apple' => 'openid email name',
                default => 'openid email',
            },
            $query['scope']
        );
        $this->assertNotEmpty($query['nonce']);
        $this->assertNotEmpty($query['state']);
        $this->assertSame($provider !== 'apple', isset($query['code_challenge']));
        $resolved = $service->resolve($provider, 'code', 'https://planify.example.test/callback', $flow);
        $this->assertTrue($user->is($resolved->user));
        $this->assertFalse($resolved->created);
        $this->assertDatabaseHas('user_identities', ['provider' => $provider, 'subject' => 'person-123', 'user_id' => $user->id]);
        Http::assertSent(fn ($request) => $request->url() === 'https://identity.example.test/token'
            && ($request['grant_type'] ?? '') === 'authorization_code'
            && ! empty($request['client_secret']));
        $user->update(['email' => 'changed@example.test']);
        $this->assertTrue($user->is($service->resolve($provider, 'code', 'https://planify.example.test/callback', $flow)->user));
        $this->assertDatabaseCount('users', 1);
    }

    public static function invalidClaims(): array
    {
        return [
            'nonce' => [['nonce' => 'wrong']],
            'issuer' => [['iss' => 'https://other.example.test']],
            'audience' => [['aud' => 'another-client']],
            'multiple audiences without azp' => [['aud' => ['mobile-client', 'other']]],
            'expired' => [['exp' => time() - 300]],
            'unverified email' => [['email_verified' => false]],
        ];
    }

    #[DataProvider('invalidClaims')]
    public function test_untrusted_or_unverified_identity_never_links_account(array $claims)
    {
        $flow = $this->provider('oidc', $claims);
        User::factory()->create(['email' => 'member@example.test']);
        try {
            app(MobileIdentityProvider::class)->resolve('oidc', 'code', 'https://planify.example.test/callback', $flow);
            $this->fail('Invalid identity was accepted.');
        } catch (ValidationException $exception) {
            $this->assertDatabaseCount('user_identities', 0);
        }
    }

    public function test_unknown_email_does_not_create_user_or_grant_roles()
    {
        $flow = $this->provider('apple');
        try {
            app(MobileIdentityProvider::class)->resolve('apple', 'code', 'https://planify.example.test/callback', $flow);
            $this->fail('Unknown account was accepted.');
        } catch (ValidationException $exception) {
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('user_identities', 0);
        }
    }

    public function test_verified_signup_creates_a_free_account_without_linking_by_email()
    {
        config(['app.hosted' => true]);
        $flow = $this->provider('google', [
            'email' => 'new-attendee@example.test',
            'name' => 'New Attendee',
        ]);

        $result = app(MobileIdentityProvider::class)->resolve(
            'google',
            'code',
            'https://planify.example.test/callback',
            $flow,
            allowSignup: true
        );

        $this->assertTrue($result->created);
        $this->assertSame('new-attendee@example.test', $result->user->email);
        $this->assertSame('active', $result->user->status);
        $this->assertNotNull($result->user->email_verified_at);
        $this->assertSame('New Attendee', $result->user->name);
        $this->assertCount(0, $result->user->systemRoles);
        $this->assertCount(0, $result->user->roles);
        $this->assertDatabaseHas('user_identities', [
            'user_id' => $result->user->id,
            'provider' => 'google',
            'subject' => 'person-123',
        ]);
    }

    public function test_verified_email_collision_requires_explicit_account_linking()
    {
        $flow = $this->provider('google');
        $existing = User::factory()->create(['email' => 'member@example.test']);

        try {
            app(MobileIdentityProvider::class)->resolve(
                'google',
                'code',
                'https://planify.example.test/callback',
                $flow,
                allowSignup: true
            );
            $this->fail('Existing accounts must not be linked by matching email.');
        } catch (ValidationException $exception) {
            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('user_identities', 0);
            $this->assertNull($existing->fresh()->deleted_at);
        }
    }

    public function test_account_owner_can_explicitly_link_a_verified_provider_identity()
    {
        $flow = $this->provider('apple', ['email' => 'private-relay@example.test']);
        $existing = User::factory()->create(['email' => 'member@example.test']);

        $result = app(MobileIdentityProvider::class)->resolve(
            'apple',
            'code',
            'https://planify.example.test/callback',
            $flow,
            linkTo: $existing
        );

        $this->assertFalse($result->created);
        $this->assertTrue($existing->is($result->user));
        $this->assertSame('member@example.test', $existing->fresh()->email);
        $this->assertDatabaseHas('user_identities', [
            'user_id' => $existing->id,
            'provider' => 'apple',
            'subject' => 'person-123',
        ]);
    }

    public function test_callback_requires_browser_bound_state_then_explicit_account_approval()
    {
        $this->provider('google');
        $user = User::factory()->create(['email' => 'member@example.test']);
        DB::table('user_identities')->insert([
            'user_id' => $user->id,
            'provider' => 'google',
            'issuer' => 'https://identity.example.test',
            'subject' => 'person-123',
        ]);
        $id = $this->postJson('/api/auth/mobile/start', [
            'challenge' => str_repeat('a', 43), 'device_name' => 'Test phone',
        ])->json('id');
        $this->withSession(['mobile_oidc' => [
            'provider' => 'google', 'id' => $id, 'state' => 'state', 'nonce' => 'nonce',
            'verifier' => 'verifier', 'expires_at' => time() + 600,
        ]])->get('/mobile/callback/google?state=state&code=code')
            ->assertRedirect('/mobile/authorize/'.$id);
        $this->assertDatabaseHas('mobile_auth_requests', ['id' => $id, 'user_id' => null]);
        $this->get('/mobile/authorize/'.$id)->assertOk()->assertSee($user->email);
        $this->post('/mobile/authorize/'.$id, ['use_candidate' => true])->assertOk();
        $this->assertDatabaseHas('mobile_auth_requests', ['id' => $id, 'user_id' => $user->id]);
        $this->get('/mobile/callback/google?state=state&code=code')->assertForbidden();
    }

    public function test_web_provider_signup_requires_terms_consent()
    {
        $this->provider('google');
        $this->get('/sign_up')->assertOk();

        $this->post('/auth/google/signup')
            ->assertSessionHasErrors('terms');

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('user_identities', 0);
    }

    public function test_web_provider_signup_creates_a_verified_free_attendee_account()
    {
        config(['app.hosted' => true]);
        $flow = $this->provider('google', [
            'email' => 'web-attendee@example.test',
            'name' => 'Web Attendee',
        ]);
        $this->withSession(['social_auth_flow' => array_merge($flow, [
            'provider' => 'google',
            'intent' => 'signup',
            'state' => 'state',
            'expires_at' => time() + 600,
        ])])->get('/auth/google/callback?state=state&code=code')
            ->assertRedirect(route('home', [], false));

        $user = User::where('email', 'web-attendee@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('active', $user->status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertCount(0, $user->systemRoles);
        $this->assertCount(0, $user->roles);
        $this->assertDatabaseHas('user_identities', [
            'user_id' => $user->id,
            'provider' => 'google',
            'subject' => 'person-123',
        ]);
    }

    public function test_web_signup_email_collision_does_not_link_existing_account()
    {
        $flow = $this->provider('google');
        $existing = User::factory()->create(['email' => 'member@example.test']);

        $this->withSession(['social_auth_flow' => array_merge($flow, [
            'provider' => 'google',
            'intent' => 'signup',
            'state' => 'state',
            'expires_at' => time() + 600,
        ])])->get('/auth/google/callback?state=state&code=code')
            ->assertRedirect(route('sign_up'))
            ->assertSessionHasErrors('login');

        $this->assertGuest();
        $this->assertSame('member@example.test', $existing->fresh()->email);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('user_identities', 0);
    }

    public function test_web_provider_linking_requires_the_authenticated_account()
    {
        $flow = $this->provider('apple', ['email' => 'private-relay@example.test']);
        $existing = User::factory()->create(['email' => 'member@example.test']);

        $this->actingAs($existing)->withSession(['social_auth_flow' => array_merge($flow, [
            'provider' => 'apple',
            'intent' => 'link',
            'user_id' => $existing->id,
            'state' => 'state',
            'expires_at' => time() + 600,
        ])])->get('/auth/apple/callback?state=state&code=code')
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('status', 'provider-linked');

        $this->assertAuthenticatedAs($existing);
        $this->assertDatabaseHas('user_identities', [
            'user_id' => $existing->id,
            'provider' => 'apple',
            'subject' => 'person-123',
        ]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_mobile_signup_stays_pending_until_terms_are_accepted()
    {
        config(['app.hosted' => true]);
        $this->provider('google', [
            'email' => 'mobile-attendee@example.test',
            'name' => 'Mobile Attendee',
        ]);
        $id = $this->postJson('/api/auth/mobile/start', [
            'challenge' => str_repeat('b', 43),
            'device_name' => 'New attendee phone',
            'platform' => 'ios',
        ])->json('id');

        $this->withSession(['mobile_oidc' => [
            'provider' => 'google',
            'id' => $id,
            'state' => 'state',
            'nonce' => 'nonce',
            'verifier' => 'verifier',
            'expires_at' => time() + 600,
        ]])->get('/mobile/callback/google?state=state&code=code')
            ->assertRedirect('/mobile/authorize/'.$id);

        $user = User::where('email', 'mobile-attendee@example.test')->sole();
        $this->assertSame('pending_registration', $user->status);
        $this->assertCount(0, $user->systemRoles);
        $this->get('/mobile/authorize/'.$id)->assertOk()->assertSee('A new free attendee account');
        $this->post('/mobile/authorize/'.$id, ['use_candidate' => true])->assertSessionHasErrors('terms');
        $this->assertSame('pending_registration', $user->fresh()->status);
        $this->assertDatabaseHas('mobile_auth_requests', ['id' => $id, 'user_id' => null]);

        $this->post('/mobile/authorize/'.$id, ['use_candidate' => true, 'terms' => '1'])->assertOk();
        $this->assertSame('active', $user->fresh()->status);
        $this->assertDatabaseHas('mobile_auth_requests', ['id' => $id, 'user_id' => $user->id]);
    }
}
