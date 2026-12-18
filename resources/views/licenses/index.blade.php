<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Organization licenses') }}</title>
</head>
<body>
    <main>
        <p><a href="{{ route('home') }}">{{ __('Back to Planify') }}</a></p>
        <h1>{{ __('Organization licenses') }}</h1>
        <p>{{ __('Installation ID') }}: <strong>{{ $installation ?: __('Not configured') }}</strong></p>
        <p>{{ __('Imported licenses cannot be revoked. Confirm the organization and term before issuing.') }}</p>
        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif
        <form method="POST" action="{{ route('licenses.store') }}">
            @csrf
            <label for="license">{{ __('Signed license') }}</label><br>
            <textarea id="license" name="license" rows="6" cols="72" maxlength="16384" required></textarea><br>
            <button type="submit">{{ __('Import license') }}</button>
        </form>
        <h2>{{ __('Find organization ID') }}</h2>
        <form method="GET" action="{{ route('licenses.index') }}">
            <label for="search">{{ __('Organization name') }}</label>
            <input id="search" name="search" value="{{ request('search') }}" maxlength="255">
            <button type="submit">{{ __('Search') }}</button>
        </form>
        <ul>
            @foreach ($organizations as $organization)
                <li>{{ $organization->name }} (#{{ $organization->id }})</li>
            @endforeach
        </ul>
        {{ $organizations->links() }}
        <h2>{{ __('Imported licenses') }}</h2>
        <table>
            <thead><tr><th>{{ __('Organization') }}</th><th>{{ __('License ID') }}</th><th>{{ __('Expires (UTC)') }}</th></tr></thead>
            <tbody>
                @foreach ($licenses as $license)
                    <tr><td>{{ $license->role_name }} (#{{ $license->role_id }})</td><td>{{ $license->license_id }}</td><td>{{ $license->expires_at ?: __('Never') }}</td></tr>
                @endforeach
            </tbody>
        </table>
        {{ $licenses->links() }}
    </main>
</body>
</html>
