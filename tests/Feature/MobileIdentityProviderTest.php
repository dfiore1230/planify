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
        $service = app(MobileIdentityProvider::class);
        [$url] = $service->authorization($provider, 'https://planify.example.test/mobile/callback/'.$provider);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('openid email', $query['scope']);
        $this->assertNotEmpty($query['nonce']);
        $this->assertNotEmpty($query['state']);
        $this->assertSame($provider !== 'apple', isset($query['code_challenge']));
        $resolved = $service->resolve($provider, 'code', 'https://planify.example.test/callback', $flow);
        $this->assertTrue($user->is($resolved));
        $this->assertDatabaseHas('user_identities', ['provider' => $provider, 'subject' => 'person-123', 'user_id' => $user->id]);
        Http::assertSent(fn ($request) => $request->url() === 'https://identity.example.test/token'
            && ($request['grant_type'] ?? '') === 'authorization_code'
            && ! empty($request['client_secret']));
        $user->update(['email' => 'changed@example.test']);
        $this->assertTrue($user->is($service->resolve($provider, 'code', 'https://planify.example.test/callback', $flow)));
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

    public function test_callback_requires_browser_bound_state_then_explicit_account_approval()
    {
        $this->provider('google');
        $user = User::factory()->create(['email' => 'member@example.test']);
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
}
