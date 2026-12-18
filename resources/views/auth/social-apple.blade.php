<x-auth-layout>
    <form method="GET" action="{{ route('auth.provider.callback', ['provider' => 'apple']) }}">
        @if (!empty($error))
            <input type="hidden" name="error" value="{{ $error }}">
        @else
            <input type="hidden" name="code" value="{{ $code }}">
        @endif
        <input type="hidden" name="state" value="{{ $state }}">
        <p class="mb-4">{{ __('Return from Apple to finish signing in to Planify.') }}</p>
        <x-primary-button>{{ __('Continue') }}</x-primary-button>
    </form>
</x-auth-layout>
