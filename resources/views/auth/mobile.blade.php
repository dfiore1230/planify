<x-auth-layout>
    <h1 class="text-xl font-semibold mb-4">{{ __('Sign in to Planify') }}</h1>
    @if ($complete)
        <p>{{ __('Signed in. Return to the app. You may close this page.') }}</p>
        @if (($pending->platform ?? 'web') === 'ios')
            <p class="mt-3">
                <a class="underline" href="planify://auth/complete?id={{ rawurlencode($pending->id) }}">Return to Planify for iOS</a>
            </p>
            <script>
                window.location.replace('planify://auth/complete?id={{ rawurlencode($pending->id) }}');
            </script>
        @elseif (($pending->platform ?? 'web') === 'android')
            <p class="mt-3">
                <a class="underline" href="planify://auth/complete?id={{ rawurlencode($pending->id) }};">Return to Planify for Android</a>
            </p>
            <script>
                window.location.replace('planify://auth/complete?id={{ rawurlencode($pending->id) }}');
            </script>
        @endif
    @else
        <p class="mb-4">{{ __('Authorize :device to access your account with your existing permissions. Only continue if you started this sign-in.', ['device' => $pending->device_name]) }}</p>
        <x-input-error :messages="$errors->all()" class="mb-4" />
        @if ($candidate)
            <form method="POST" action="{{ route('mobile.approve', ['id' => $pending->id]) }}" class="mb-4">
                @csrf
                <input type="hidden" name="use_candidate" value="1">
                @if ($candidateRequiresConsent)
                    <p class="mb-3">{{ __('A new free attendee account will be created for this verified provider identity.') }}</p>
                    <label class="mb-4 flex items-start gap-2 text-sm">
                        <input type="checkbox" name="terms" value="1" required>
                        <span>
                            {!! __('I agree to the :terms and :privacy.', [
                                'terms' => '<a class="underline" href="'.route('terms.show').'" target="_blank">'.__('messages.terms_of_service').'</a>',
                                'privacy' => '<a class="underline" href="'.route('privacy.show').'" target="_blank">'.__('messages.privacy_policy').'</a>',
                            ]) !!}
                        </span>
                    </label>
                @endif
                <x-primary-button>{{ __('Continue as :email', ['email' => $candidate->email]) }}</x-primary-button>
            </form>
        @endif
        <form method="POST" action="{{ route('mobile.approve', ['id' => $pending->id]) }}">
            @csrf
            <x-input-label for="email" :value="__('messages.email')" />
            <x-text-input id="email" name="email" type="email" required autocomplete="username" class="block w-full mb-4" />
            <x-input-label for="password" :value="__('messages.password')" />
            <x-text-input id="password" name="password" type="password" required autocomplete="current-password" class="block w-full mb-4" />
            <x-primary-button>{{ __('Sign in and authorize app') }}</x-primary-button>
        </form>
        @foreach ($providers as $provider => $configuration)
            <p class="mt-4"><a class="underline" href="{{ route('mobile.provider', ['id' => $pending->id, 'provider' => $provider]) }}">{{ __('Continue with :provider', ['provider' => $configuration['label']]) }}</a></p>
        @endforeach
        <p class="mt-4 text-sm">{{ __('New users can create a free attendee account with a verified Google or Apple identity. Existing accounts must be linked after signing in.') }}</p>
        <p class="mt-4"><a class="underline" href="{{ route('password.request') }}">{{ __('messages.reset_password') }}</a></p>
    @endif
</x-auth-layout>
