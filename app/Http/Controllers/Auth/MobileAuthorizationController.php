<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MobileIdentityProvider;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class MobileAuthorizationController extends Controller
{
    public function show(Request $request, string $id, MobileIdentityProvider $providers)
    {
        $pending = $this->pending($id);
        $candidate = User::find($request->session()->get('mobile_candidate.'.$id));

        return response()->view('auth.mobile', [
            'pending' => $pending,
            'candidate' => $candidate,
            'candidateRequiresConsent' => $candidate?->status === 'pending_registration',
            'providers' => $providers->providers(),
            'complete' => false,
        ])->header('Cache-Control', 'no-store');
    }

    public function approve(Request $request, string $id)
    {
        $pending = $this->pending($id);
        if ($request->boolean('use_candidate')) {
            $candidateKey = 'mobile_candidate.'.$id;
            $user = User::find($request->session()->get($candidateKey));
            abort_unless($user, 403, 'Sign-in candidate is no longer available.');
            if ($user->status === 'pending_registration') {
                $request->validate(['terms' => ['accepted']]);
                $user->status = 'active';
                $user->save();
                event(new Registered($user));
            }
            $request->session()->forget($candidateKey);
        } else {
            $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
            $key = 'mobile-login:'.hash('sha256', strtolower($data['email']).'|'.$request->ip());
            if (RateLimiter::tooManyAttempts($key, 5)) {
                throw ValidationException::withMessages(['login' => 'Too many sign-in attempts. Try again in one minute.']);
            }
            $user = User::where('email', strtolower($data['email']))->first();
            if (! $user || ! Hash::check($data['password'], $user->getAuthPassword()) || ! $user->isActive()) {
                RateLimiter::hit($key, 60);
                throw ValidationException::withMessages(['login' => trans('auth.failed')]);
            }
            RateLimiter::clear($key);
        }
        abort_unless($user && $user->isActive(), 403, 'Account is inactive.');
        DB::table('mobile_auth_requests')->where('id', $id)->whereNull('user_id')
            ->update(['user_id' => $user->id]);

        return response()->view('auth.mobile', [
            'pending' => $pending, 'candidate' => null, 'providers' => [], 'complete' => true,
        ])->header('Cache-Control', 'no-store');
    }

    public function redirect(Request $request, string $id, string $provider, MobileIdentityProvider $providers)
    {
        $this->pending($id);
        [$url, $flow] = $providers->authorization($provider, route('mobile.callback', ['provider' => $provider]));
        $flow['id'] = $id;
        $flow['provider'] = $provider;
        $flow['expires_at'] = time() + 600;
        $request->session()->put('mobile_oidc', $flow);

        return redirect()->away($url)->header('Cache-Control', 'no-store');
    }

    public function applePost(Request $request)
    {
        // Apple's cross-site POST has no SameSite=Lax session cookie. Continue via
        // a same-origin GET before checking the state bound to the browser session.
        $data = $request->validate([
            'state' => 'required|string|max:128',
            'code' => 'required_without:error|nullable|string|max:4096',
            'error' => 'required_without:code|nullable|string|max:256',
        ]);

        return response()->view('auth.mobile-apple', $data)->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request, string $provider, MobileIdentityProvider $providers)
    {
        $flow = $request->session()->pull('mobile_oidc');
        abort_unless($flow && $flow['provider'] === $provider && $flow['expires_at'] > time()
            && is_string($request->query('state'))
            && hash_equals($flow['state'], $request->query('state')), 403, 'Invalid sign-in state. Start again in the app.');
        $this->pending($flow['id']);
        if ($request->has('error')) {
            return redirect()->route('mobile.authorize', ['id' => $flow['id']])
                ->withErrors(['login' => 'Provider sign-in was cancelled or declined.']);
        }
        $data = $request->validate(['code' => 'required|string|max:4096']);
        try {
            $result = $providers->resolve(
                $provider,
                $data['code'],
                route('mobile.callback', ['provider' => $provider]),
                $flow,
                allowSignup: true,
                deferActivation: true
            );
        } catch (ValidationException $exception) {
            return redirect()->route('mobile.authorize', ['id' => $flow['id']])->withErrors($exception->errors());
        }
        $request->session()->put('mobile_candidate.'.$flow['id'], $result->user->id);

        return redirect()->route('mobile.authorize', ['id' => $flow['id']]);
    }

    private function pending(string $id): object
    {
        $pending = DB::table('mobile_auth_requests')->where('id', $id)->first();
        abort_unless($pending && ! $pending->user_id && now()->lt($pending->expires_at), 410, 'Sign-in expired or already completed. Return to the app.');

        return $pending;
    }
}
