<x-app-admin-layout>
    <div class="py-12">
        <div class="max-w-7xl mx-auto space-y-6">
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow-md sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow-md sm:rounded-lg">
                <div class="max-w-xl">
                    <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">{{ __('Connected sign-in methods') }}</h2>
                    <p class="mt-1 mb-4 text-sm text-gray-600 dark:text-gray-400">
                        {{ __('Connect a verified Google or Apple identity after signing in. Existing accounts are never linked automatically by email.') }}
                    </p>
                    @if (session('status') === 'provider-linked')
                        <p class="mb-4 text-sm text-green-600 dark:text-green-400">{{ __('Sign-in method connected.') }}</p>
                    @endif
                    <x-input-error :messages="$errors->get('login')" class="mb-4" />
                    <div class="space-y-3">
                        @foreach (['google' => 'Google', 'apple' => 'Apple'] as $provider => $label)
                            @if (in_array($provider, $linkedProviders, true))
                                <p class="text-sm text-gray-700 dark:text-gray-300">{{ $label }} — {{ __('Connected') }}</p>
                            @elseif (array_key_exists($provider, $socialProviders))
                                <form method="POST" action="{{ route('profile.connections.start', ['provider' => $provider]) }}">
                                    @csrf
                                    <x-primary-button>{{ __('Connect :provider', ['provider' => $label]) }}</x-primary-button>
                                </form>
                            @endif
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow-md sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-password-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow-md sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.delete-user-form')
                </div>
            </div>
        </div>
    </div>
</x-app-admin-layout>
