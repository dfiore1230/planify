<?php

namespace App\Services;

use App\Models\User;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileIdentityProvider
{
    public function providers(): array
    {
        return array_filter(config('mobile_auth.providers'), fn ($provider) =>
            ! empty($provider['issuer']) && ! empty($provider['client_id']));
    }

    public function configuration(string $provider): array
    {
        $config = $this->providers()[$provider] ?? null;
        abort_unless($config, 404);
        $issuer = rtrim($config['issuer'], '/');
        $this->https($issuer);
        $metadata = Http::timeout(15)->withoutRedirecting()
            ->get($issuer.'/.well-known/openid-configuration')->throw()->json();
        abort_unless(($metadata['issuer'] ?? null) === $issuer, 502, 'Identity provider issuer mismatch.');
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            $this->https($metadata[$key] ?? '');
        }

        return [$config, $metadata];
    }

    public function authorization(string $provider, string $redirect): array
    {
        [$config, $metadata] = $this->configuration($provider);
        $flow = [
            'state' => Str::random(64),
            'nonce' => Str::random(64),
            'verifier' => Str::random(64),
        ];
        $parameters = [
            'client_id' => $config['client_id'],
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $flow['state'],
            'nonce' => $flow['nonce'],
        ];
        // Apple does not support PKCE for its web authorization endpoint.
        if ($provider === 'apple') {
            $parameters['response_mode'] = 'form_post';
        } else {
            $parameters['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $flow['verifier'], true)), '+/', '-_'), '=');
            $parameters['code_challenge_method'] = 'S256';
        }

        return [$metadata['authorization_endpoint'].'?'.http_build_query($parameters), $flow];
    }

    public function resolve(string $provider, string $code, string $redirect, array $flow): User
    {
        [$config, $metadata] = $this->configuration($provider);
        $secret = $config['client_secret'] ?? null;
        if ($provider === 'apple') {
            abort_unless(! empty($config['private_key']) && ! empty($config['team_id']) && ! empty($config['key_id']),
                503, 'Apple sign-in is not fully configured.');
            $secret = JWT::encode([
                'iss' => $config['team_id'],
                'iat' => time(),
                'exp' => time() + 300,
                'aud' => 'https://appleid.apple.com',
                'sub' => $config['client_id'],
            ], str_replace('\\n', "\n", $config['private_key']), 'ES256', $config['key_id']);
        }
        $parameters = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $config['client_id'],
            'redirect_uri' => $redirect,
        ];
        $methods = $metadata['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
        $basic = $secret && $provider !== 'apple' && ! in_array('client_secret_post', $methods, true);
        if ($secret && ! $basic) {
            $parameters['client_secret'] = $secret;
        }
        if ($provider !== 'apple') {
            $parameters['code_verifier'] = $flow['verifier'];
        }
        $http = Http::asForm()->timeout(15)->withoutRedirecting();
        if ($basic) {
            $http = $http->withBasicAuth($config['client_id'], $secret);
        }
        $response = $http->post($metadata['token_endpoint'], $parameters);
        // Never expose token endpoint bodies or authorization codes in errors.
        abort_unless($response->successful(), 502, 'Identity provider could not complete sign-in.');
        $idToken = $response->json('id_token');
        abort_unless(is_string($idToken), 502, 'Identity provider did not return an ID token.');
        $keys = Http::timeout(15)->withoutRedirecting()->get($metadata['jwks_uri'])->throw()->json();
        // Explicitly restrict asymmetric algorithms, regardless of provider-supplied metadata.
        $keys['keys'] = array_map(function ($key) {
            if (! isset($key['alg'])) {
                $key['alg'] = ($key['kty'] ?? null) === 'RSA' ? 'RS256'
                    : ((($key['crv'] ?? null) === 'P-256') ? 'ES256' : '');
            }
            return $key;
        }, $keys['keys'] ?? []);
        $keys['keys'] = array_values(array_filter($keys['keys'], fn ($key) =>
            in_array($key['alg'] ?? '', ['RS256', 'ES256'], true) && ($key['use'] ?? 'sig') === 'sig'));
        try {
            $claims = JWT::decode($idToken, JWK::parseKeySet($keys));
        } catch (\UnexpectedValueException | \DomainException | \InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['login' => 'Invalid identity provider response.']);
        }
        $audience = (array) ($claims->aud ?? []);
        $valid = ($claims->iss ?? null) === $metadata['issuer']
            && in_array($config['client_id'], $audience, true)
            && (count($audience) === 1 || ($claims->azp ?? null) === $config['client_id'])
            && is_int($claims->exp ?? null) && is_int($claims->iat ?? null)
            && $claims->exp > time()
            && $claims->iat <= time() + 60
            && is_string($claims->sub ?? null) && $claims->sub !== ''
            && is_string($claims->nonce ?? null)
            && hash_equals($flow['nonce'], $claims->nonce);
        if (! $valid) {
            throw ValidationException::withMessages(['login' => 'Invalid identity provider response.']);
        }

        return DB::transaction(function () use ($provider, $claims) {
            $identity = DB::table('user_identities')->where([
                'provider' => $provider, 'issuer' => $claims->iss, 'subject' => $claims->sub,
            ])->first();
            $user = $identity ? User::find($identity->user_id) : null;
            if (! $identity && in_array($claims->email_verified ?? false, [true, 'true'], true)
                && is_string($claims->email ?? null)) {
                $user = User::where('email', Str::lower($claims->email))
                    ->whereNotNull('email_verified_at')->lockForUpdate()->first();
                if ($user && $user->isActive()) {
                    // A provider identity never moves to a different account automatically.
                    $other = DB::table('user_identities')->where([
                        'user_id' => $user->id, 'provider' => $provider, 'issuer' => $claims->iss,
                    ])->exists();
                    if ($other) {
                        $user = null;
                    } else {
                        DB::table('user_identities')->insert([
                            'user_id' => $user->id, 'provider' => $provider,
                            'issuer' => $claims->iss, 'subject' => $claims->sub,
                        ]);
                    }
                }
            }
            if (! $user || ! $user->isActive()) {
                throw ValidationException::withMessages([
                    'login' => 'No active Planify account matches this identity. Contact your administrator.',
                ]);
            }

            return $user;
        });
    }

    private function https(string $url): void
    {
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST),
            503, 'Identity provider must use HTTPS.');
    }
}
