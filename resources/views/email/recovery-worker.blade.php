@if ($canRecover && $campaign->status === \App\Models\EmailCampaign::STATUS_SENDING)
    <div class="mt-3 text-sm text-amber-700 dark:text-amber-400">
        <p>Only use this if the original worker has stopped. If it is still running, resuming may send duplicate emails. This does not stop the worker or send the campaign.</p>
        <form method="POST" action="{{ $workerStoppedUrl }}" class="mt-2 space-y-2">
            @csrf
            <label class="block">
                <input type="checkbox" name="worker_stopped" value="1" required>
                I verified that the original worker has stopped.
            </label>
            <x-input-error :messages="$errors->get('worker_stopped')" />
            <x-input-error :messages="$errors->get('recovery')" />
            <button type="submit" class="text-indigo-600 hover:text-indigo-800">Mark stopped for review</button>
        </form>
    </div>
@endif
