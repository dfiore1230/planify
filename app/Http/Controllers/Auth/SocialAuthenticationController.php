<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MobileIdentityProvider;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class SocialAuthenticationController extends Controller
{
    private const PROVIDERS = ['google', 'apple'];

    public function start(Request $request, string $provider, string $intent, MobileIdentityProvider $providers): RedirectResponse
    {
        abort_unless(in_array($provider, self::PROVIDERS, true), 404);
        abort_unless(in_array($intent, ['signup', 'login'], true), 404);
        abort_unless(array_key_exists($provider, $providers->socialProviders()), 404);
        abort_if($request->user(), 403, 'Sign out before starting a new sign-in.');

        if ($intent === 'signup') {
            $request->validate(['terms' => ['accepted']]);
        }

        [$url, $flow] = $providers->authorization($provider, route('auth.provider.callback', ['provider' => $provider]));
        $flow['provider'] = $provider;
        $flow['intent'] = $intent;
        $flow['expires_at'] = time() + 600;
        $request->session()->put('social_auth_flow', $flow);

        return redirect()->away($url)->header('Cache-Control', 'no-store');
    }

    public function startLink(Request $request, string $provider, MobileIdentityProvider $providers): RedirectResponse
    {
        abort_unless(in_array($provider, self::PROVIDERS, true), 404);
        abort_unless(array_key_exists($provider, $providers->socialProviders()), 404);
        abort_unless($request->user()?->hasVerifiedEmail(), 403, 'Verify your account email before linking a provider.');

        [$url, $flow] = $providers->authorization($provider, route('auth.provider.callback', ['provider' => $provider]));
        $flow['provider'] = $provider;
        $flow['intent'] = 'link';
        $flow['user_id'] = $request->user()->id;
        $flow['expires_at'] = time() + 600;
        $request->session()->put('social_auth_flow', $flow);

        return redirect()->away($url)->header('Cache-Control', 'no-store');
    }

    public function applePost(Request $request)
    {
        $data = $request->validate([
            'state' => ['required', 'string', 'max:128'],
            'code' => ['required_without:error', 'nullable', 'string', 'max:4096'],
            'error' => ['required_without:code', 'nullable', 'string', 'max:256'],
        ]);

        return response()->view('auth.social-apple', $data)
            ->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request, string $provider, MobileIdentityProvider $providers): RedirectResponse
    {
        abort_unless(in_array($provider, self::PROVIDERS, true), 404);
        $flow = $request->session()->pull('social_auth_flow');
        abort_unless(
            $flow
                && ($flow['provider'] ?? null) === $provider
                && ($flow['expires_at'] ?? 0) > time()
                && is_string($request->query('state'))
                && hash_equals($flow['state'], $request->query('state')),
            403,
            'Invalid sign-in state. Start again.'
        );

        if ($request->has('error')) {
            return $this->failureRedirect($flow['intent'])
                ->withErrors(['login' => 'Provider sign-in was cancelled or declined.']);
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:4096']]);
        $intent = $flow['intent'];
        $linkTo = null;

        if ($intent === 'link') {
            $linkTo = User::find($flow['user_id'] ?? null);
            if (! $linkTo || Auth::id() !== $linkTo->id) {
                return redirect()->route('login')
                    ->withErrors(['login' => 'Sign in again before connecting this provider.']);
            }
        }

        try {
            $result = $providers->resolve(
                $provider,
                $data['code'],
                route('auth.provider.callback', ['provider' => $provider]),
                $flow,
                $linkTo,
                $intent === 'signup'
            );
        } catch (ValidationException $exception) {
            return $this->failureRedirect($intent)->withErrors($exception->errors());
        }

        if ($intent === 'link') {
            return redirect()->route('profile.edit')->with('status', 'provider-linked');
        }

        if ($result->created) {
            event(new Registered($result->user));
        }

        Auth::login($result->user, true);
        $request->session()->regenerate();

        return redirect()->intended(route('home', [], false));
    }

    private function failureRedirect(string $intent): RedirectResponse
    {
        return match ($intent) {
            'signup' => redirect()->route('sign_up'),
            'link' => redirect()->route('profile.edit'),
            default => redirect()->route('login'),
        };
    }
}
