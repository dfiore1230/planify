<x-app-admin-layout>
    <div class="py-10">
        <div class="mx-auto max-w-6xl space-y-6">
            <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-100 dark:bg-gray-900 dark:ring-gray-800">
                <a href="{{ route('settings.index') }}" class="mb-4 inline-block text-sm font-medium text-[#4E81FA] hover:underline">
                    {{ __('messages.settings') }}
                </a>
                <h1 class="text-2xl font-semibold text-gray-900 dark:text-white">{{ __('Organization licenses') }}</h1>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                    {{ __('Installation ID') }}:
                    <strong class="break-all font-mono">{{ $installation ?: __('Not configured') }}</strong>
                </p>
                <p class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                    {{ __('Removing a license only affects this installation. A valid signed license can be imported again.') }}
                </p>
                @if (session('status'))
                    <div role="status" class="mt-4 rounded-lg border border-green-100 bg-green-50 p-4 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-200">
                        {{ session('status') }}
                    </div>
                @endif
                @if ($errors->any())
                    <div role="alert" class="mt-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">
                        @foreach ($errors->all() as $error)
                            <p>{{ $error }}</p>
                        @endforeach
                    </div>
                @endif
                <form method="POST" action="{{ route('licenses.store') }}" class="mt-6 space-y-4">
                    @csrf
                    <div>
                        <x-input-label for="license" :value="__('Signed license')" />
                        <textarea id="license" name="license" rows="6" maxlength="16384" required spellcheck="false"
                            class="mt-2 block w-full rounded-md border-gray-300 font-mono text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"></textarea>
                    </div>
                    <x-primary-button>{{ __('Import license') }}</x-primary-button>
                </form>
            </section>

            <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-100 dark:bg-gray-900 dark:ring-gray-800">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Find organization ID') }}</h2>
                <form method="GET" action="{{ route('licenses.index') }}" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="flex-1">
                        <x-input-label for="search" :value="__('Organization name')" />
                        <x-text-input id="search" name="search" :value="request('search')" maxlength="255" class="mt-2 block w-full" />
                    </div>
                    <x-primary-button>{{ __('Search') }}</x-primary-button>
                </form>
                <ul class="mt-4 divide-y divide-gray-100 text-sm text-gray-900 dark:divide-gray-800 dark:text-gray-100">
                    @forelse ($organizations as $organization)
                        <li class="py-3">{{ $organization->name }} <span class="text-gray-500 dark:text-gray-400">(#{{ $organization->id }})</span></li>
                    @empty
                        <li class="py-4 text-gray-500 dark:text-gray-400">{{ __('No organizations found.') }}</li>
                    @endforelse
                </ul>
                <div class="mt-4">{{ $organizations->links() }}</div>
            </section>

            <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-100 dark:bg-gray-900 dark:ring-gray-800">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Imported licenses') }}</h2>
                <div class="mt-4 overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-800">
                    <table class="min-w-full divide-y divide-gray-200 text-left text-sm dark:divide-gray-800">
                        <thead class="bg-gray-50 text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                            <tr>
                                <th scope="col" class="px-4 py-3 font-semibold">{{ __('Organization') }}</th>
                                <th scope="col" class="px-4 py-3 font-semibold">{{ __('License ID') }}</th>
                                <th scope="col" class="px-4 py-3 font-semibold">{{ __('Expires (UTC)') }}</th>
                                <th scope="col" class="px-4 py-3 font-semibold">{{ __('Status') }}</th>
                                <th scope="col" class="px-4 py-3 font-semibold">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 text-gray-900 dark:divide-gray-800 dark:text-gray-100">
                            @forelse ($licenses as $license)
                                <tr>
                                    <td class="px-4 py-3">{{ $license->role_name }} (#{{ $license->role_id }})</td>
                                    <td class="break-all px-4 py-3 font-mono">{{ $license->license_id }}</td>
                                    <td class="whitespace-nowrap px-4 py-3">{{ $license->expires_at ?: __('Never') }}</td>
                                    <td class="px-4 py-3">{{ $license->removed_at ? __('Removed') : __('Imported') }}</td>
                                    <td class="px-4 py-3">
                                        @if (! $license->removed_at)
                                            <form method="POST" action="{{ route('licenses.destroy', $license->license_id) }}" onsubmit="return confirm(@js(__('Remove this license from this installation?')));">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="font-medium text-red-600 hover:underline dark:text-red-400">{{ __('Remove') }}</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-4 py-6 text-center text-gray-500 dark:text-gray-400">{{ __('No licenses imported yet.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $licenses->links() }}</div>
            </section>
        </div>
    </div>
</x-app-admin-layout>
