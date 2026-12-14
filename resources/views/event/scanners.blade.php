<section class="rounded-lg bg-white p-6 shadow-sm dark:bg-gray-800">
    <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">{{ __('messages.event_scanners') }}</h2>
    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('messages.event_scanners_description') }}</p>
    <form method="POST" action="{{ route('events.scanners.update', ['hash' => \App\Utils\UrlUtils::encodeId($event->id)]) }}" class="mt-4">
        @csrf
        @method('PUT')
        @foreach ($scannerUsers as $scanner)
            <label class="mb-2 flex items-center gap-2 text-sm text-gray-900 dark:text-gray-100">
                <input type="checkbox" name="scanner_ids[]" value="{{ $scanner->id }}"
                    @checked(in_array($scanner->id, old('scanner_ids', $event->scanners->modelKeys())))>
                <span>{{ $scanner->name }} ({{ $scanner->email }})</span>
            </label>
        @endforeach
        @if ($scannerUsers->isEmpty())
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('messages.no_scanner_users') }}</p>
        @endif
        <x-input-error :messages="$errors->get('scanner_ids')" class="mt-2" />
        <x-primary-button class="mt-3">{{ __('messages.save') }}</x-primary-button>
    </form>
</section>
