@if ($canRecover && $campaign->status === \App\Models\EmailCampaign::STATUS_FAILED && in_array($recipient->status, [\App\Models\EmailCampaignRecipient::STATUS_UNKNOWN, \App\Models\EmailCampaignRecipient::STATUS_RETRY], true))
    <form method="POST" action="{{ $reviewUrl }}" class="space-y-2">
        @csrf
        <label class="sr-only" for="decision-{{ $recipient->id }}">Review decision</label>
        <select id="decision-{{ $recipient->id }}" name="decision" required class="text-sm rounded-md dark:bg-gray-900 dark:text-gray-100">
            <option value="">Choose outcome</option>
            @if ($recipient->status === \App\Models\EmailCampaignRecipient::STATUS_UNKNOWN)
                <option value="accepted">Provider accepted</option>
                <option value="not_sent">Confirmed not sent; retry on resume</option>
            @endif
            <option value="skip">Skip recipient</option>
        </select>
        <label class="block text-xs">
            <input type="checkbox" required> I reviewed this outcome; retrying an accepted message can send a duplicate.
        </label>
        <button type="submit" class="text-sm text-indigo-600 hover:text-indigo-800">Save review</button>
    </form>
@endif
