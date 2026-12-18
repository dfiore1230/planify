@if ($canRecover && $campaign->status === \App\Models\EmailCampaign::STATUS_SCHEDULED)
    <form method="POST" action="{{ $requeueUrl }}" class="mt-3 text-sm">
        @csrf
        <p class="text-gray-600 dark:text-gray-300">If queue dispatch failed or a queued job was lost, requeue this campaign. Its scheduled time is preserved; only one queued job can claim it.</p>
        <x-input-error :messages="$errors->get('recovery')" class="mt-2" />
        <x-input-error :messages="$errors->get('scheduled_at')" class="mt-2" />
        <button type="submit" class="mt-2 text-indigo-600 hover:text-indigo-800">Requeue scheduled campaign</button>
    </form>
@endif
