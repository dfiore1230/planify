<?php

namespace App\Services;

use App\Models\User;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileIdentityProvider
{
    public function providers(): array
    {
        return array_filter(
            config('mobile_auth.providers'),
            fn ($provider, $name) => ! empty($provider['issuer'])
                && ! empty($provider['client_id'])
                && ($name !== 'apple'
                    || (! empty($provider['team_id'])
                        && ! empty($provider['key_id'])
                        && ! empty($provider['private_key']))),
            ARRAY_FILTER_USE_BOTH
        );
    }

    public function socialProviders(): array
    {
        $providers = array_intersect_key($this->providers(), ['google' => true, 'apple' => true]);

        if (empty($providers['google']['client_secret'])) {
            unset($providers['google']);
        }

        if (empty($providers['apple']['team_id'])
            || empty($providers['apple']['key_id'])
            || empty($providers['apple']['private_key'])) {
            unset($providers['apple']);
        }

        return $providers;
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
        $scope = match ($provider) {
            'google' => 'openid email profile',
            'apple' => 'openid email name',
            default => 'openid email',
        };
        $parameters = [
            'client_id' => $config['client_id'],
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => $scope,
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

    public function resolve(
        string $provider,
        string $code,
        string $redirect,
        array $flow,
        ?User $linkTo = null,
        bool $allowSignup = false,
        bool $deferActivation = false
    ): IdentityProviderResult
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

        $emailVerified = in_array($claims->email_verified ?? false, [true, 'true'], true);
        $email = is_string($claims->email ?? null) ? Str::lower(trim($claims->email)) : null;

        if ($linkTo && (! $linkTo->isActive() || ! $linkTo->hasVerifiedEmail())) {
            throw ValidationException::withMessages([
                'login' => 'Verify your Planify account email before connecting a sign-in provider.',
            ]);
        }

        return DB::transaction(function () use (
            $provider,
            $claims,
            $emailVerified,
            $email,
            $linkTo,
            $allowSignup,
            $deferActivation
        ) {
            $identity = DB::table('user_identities')->where([
                'provider' => $provider, 'issuer' => $claims->iss, 'subject' => $claims->sub,
            ])->first();
            $user = $identity ? User::find($identity->user_id) : null;

            if ($identity) {
                if (! $user) {
                    throw ValidationException::withMessages(['login' => 'This sign-in identity is no longer available.']);
                }

                if ($linkTo && $user->id !== $linkTo->id) {
                    throw ValidationException::withMessages([
                        'login' => 'This provider is already connected to another Planify account.',
                    ]);
                }

                if ($user->status === 'pending_registration' && $deferActivation) {
                    return new IdentityProviderResult($user, true);
                }

                if (! $user->isActive()) {
                    throw ValidationException::withMessages(['login' => 'This Planify account is inactive.']);
                }

                return new IdentityProviderResult($user, false);
            }

            if (! $emailVerified || ! $email) {
                throw ValidationException::withMessages([
                    'login' => 'The identity provider did not verify an email address for this account.',
                ]);
            }

            if ($linkTo) {
                $alreadyConnected = DB::table('user_identities')
                    ->where('user_id', $linkTo->id)
                    ->where('provider', $provider)
                    ->where('issuer', $claims->iss)
                    ->exists();
                if ($alreadyConnected) {
                    throw ValidationException::withMessages([
                        'login' => 'Disconnect the existing provider account before connecting another one.',
                    ]);
                }

                DB::table('user_identities')->insert([
                    'user_id' => $linkTo->id,
                    'provider' => $provider,
                    'issuer' => $claims->iss,
                    'subject' => $claims->sub,
                ]);

                return new IdentityProviderResult($linkTo, false);
            }

            $existingUser = User::where('email', $email)->lockForUpdate()->first();
            if (! $allowSignup || $existingUser) {
                throw ValidationException::withMessages([
                    'login' => 'This provider is not linked. Sign in to your existing account and connect it from Account settings, or use Sign up to create a new account.',
                ]);
            }

            $name = trim((string) ($claims->name ?? ''));
            if ($name === '') {
                $name = trim((string) ($claims->given_name ?? '').' '.(string) ($claims->family_name ?? ''));
            }
            if ($name === '') {
                $name = Str::before($email, '@');
            }

            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make(Str::random(64)),
                'status' => $deferActivation ? 'pending_registration' : 'active',
                'timezone' => 'America/New_York',
                'language_code' => 'en',
            ]);
            $user->email_verified_at = now();
            $user->save();

            DB::table('user_identities')->insert([
                'user_id' => $user->id,
                'provider' => $provider,
                'issuer' => $claims->iss,
                'subject' => $claims->sub,
            ]);

            return new IdentityProviderResult($user, true);
        });
    }

    private function https(string $url): void
    {
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST),
            503, 'Identity provider must use HTTPS.');
    }
}
