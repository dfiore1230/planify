<x-app-admin-layout>
    <div class="py-12">
        <div class="max-w-6xl mx-auto space-y-6">
            <h1 class="text-2xl font-semibold text-gray-900 dark:text-white">Campaign Recovery</h1>
            <p class="text-sm text-gray-600 dark:text-gray-400">Administrator recovery for all campaign scopes, including campaigns spanning multiple events. Verify provider outcomes before retrying uncertain deliveries.</p>
            <a href="{{ route('email.index') }}" class="text-sm text-indigo-600 hover:text-indigo-800">Back to Email</a>
            <div class="bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg p-4 sm:p-6">
                <ul class="space-y-4">
                    @forelse ($campaigns as $campaign)
                        <li class="text-sm text-gray-600 dark:text-gray-300">
                            <a href="{{ route('email.recovery.show', $campaign) }}" class="text-indigo-600 hover:text-indigo-800">{{ $campaign->subject }}</a>
                            <span>{{ ucfirst($campaign->status) }}</span>
                            <p>Lists: {{ $campaign->lists->pluck('name')->join(', ') ?: 'No remaining lists' }}</p>
                        </li>
                    @empty
                        <li class="text-sm text-gray-500">No campaigns awaiting processing or review.</li>
                    @endforelse
                </ul>
                <div class="mt-4">{{ $campaigns->links() }}</div>
            </div>
        </div>
    </div>
</x-app-admin-layout>
