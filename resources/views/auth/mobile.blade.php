<x-auth-layout>
    <h1 class="text-xl font-semibold mb-4">{{ __('Sign in to Planify') }}</h1>
    @if ($complete)
        <p>{{ __('Signed in. Return to the app. You may close this page.') }}</p>
    @else
        <p class="mb-4">{{ __('Authorize :device to access your account with your existing permissions. Only continue if you started this sign-in.', ['device' => $pending->device_name]) }}</p>
        <x-input-error :messages="$errors->all()" class="mb-4" />
        @if ($candidate)
            <form method="POST" action="{{ route('mobile.approve', ['id' => $pending->id]) }}" class="mb-4">
                @csrf
                <input type="hidden" name="use_candidate" value="1">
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
        <p class="mt-4"><a class="underline" href="{{ route('password.request') }}">{{ __('messages.reset_password') }}</a></p>
    @endif
</x-auth-layout>
