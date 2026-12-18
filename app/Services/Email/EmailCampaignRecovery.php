<?php

namespace App\Services\Email;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailCampaignRecipientStat;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmailCampaignRecovery
{
    public function __construct(private AuditLogger $audit, private EmailCampaignQueue $queue) {}

    public function requeue(EmailCampaign $campaign, User $user): void
    {
        $scheduledAt = DB::transaction(function () use ($campaign, $user) {
            $campaign = EmailCampaign::query()->lockForUpdate()->findOrFail($campaign->id);
            if ($campaign->status !== EmailCampaign::STATUS_SCHEDULED) {
                throw ValidationException::withMessages(['recovery' => 'Only scheduled campaigns can be requeued.']);
            }
            $this->queue->validate($campaign->scheduled_at);
            $this->audit->log($user, 'email.campaign_requeue', 'email_campaign', $campaign->id);

            return $campaign->scheduled_at;
        });

        // Duplicate jobs are safe: only one can claim a scheduled campaign.
        $this->queue->dispatch($campaign->id, $scheduledAt);
    }

    public function markWorkerStopped(EmailCampaign $campaign, User $user): void
    {
        DB::transaction(function () use ($campaign, $user) {
            $campaign = EmailCampaign::query()->lockForUpdate()->findOrFail($campaign->id);
            if ($campaign->status !== EmailCampaign::STATUS_SENDING) {
                throw ValidationException::withMessages(['recovery' => 'Only campaigns marked as sending can be reconciled this way.']);
            }

            $campaign->status = EmailCampaign::STATUS_FAILED;
            $campaign->save();
            EmailCampaignRecipientStat::recalculate($campaign->id);
            $this->audit->log($user, 'email.worker_stopped', 'email_campaign', $campaign->id);
        });
    }

    public function resolve(EmailCampaign $campaign, EmailCampaignRecipient $recipient, string $decision, User $user): void
    {
        DB::transaction(function () use ($campaign, $recipient, $decision, $user) {
            $campaign = EmailCampaign::query()->lockForUpdate()->findOrFail($campaign->id);
            if ($campaign->status !== EmailCampaign::STATUS_FAILED) {
                throw ValidationException::withMessages(['recovery' => 'Only stopped campaigns can be reviewed.']);
            }
            $recipient = EmailCampaignRecipient::query()->where('campaign_id', $campaign->id)
                ->lockForUpdate()->findOrFail($recipient->id);
            if ($recipient->status !== EmailCampaignRecipient::STATUS_UNKNOWN
                && ! ($recipient->status === EmailCampaignRecipient::STATUS_RETRY && $decision === 'skip')) {
                throw ValidationException::withMessages(['recovery' => 'This recipient is no longer awaiting review.']);
            }
            $recipient->status = match ($decision) {
                'accepted' => EmailCampaignRecipient::STATUS_ACCEPTED,
                'not_sent' => EmailCampaignRecipient::STATUS_RETRY,
                'skip' => EmailCampaignRecipient::STATUS_SKIPPED,
                default => throw ValidationException::withMessages(['recovery' => 'Invalid review decision.']),
            };
            $recipient->save();
            EmailCampaignRecipientStat::recalculate($campaign->id);
            $this->audit->log($user, 'email.recipient_review', 'email_campaign', $campaign->id, [
                'recipient_id' => $recipient->id,
                'decision' => $decision,
            ]);
        });
    }

    public function resume(EmailCampaign $campaign, User $user): void
    {
        $this->queue->validate(null);
        DB::transaction(function () use ($campaign, $user) {
            $campaign = EmailCampaign::query()->lockForUpdate()->findOrFail($campaign->id);
            if ($campaign->status !== EmailCampaign::STATUS_FAILED) {
                throw ValidationException::withMessages(['recovery' => 'Only stopped campaigns can be resumed.']);
            }
            if ($campaign->recipients()->where('status', EmailCampaignRecipient::STATUS_UNKNOWN)->exists()) {
                throw ValidationException::withMessages(['recovery' => 'Review every unknown recipient before resuming.']);
            }
            $campaign->status = EmailCampaign::STATUS_SCHEDULED;
            $campaign->scheduled_at = null;
            $campaign->save();
            $this->audit->log($user, 'email.campaign_resume', 'email_campaign', $campaign->id);
        });

        $this->queue->dispatch($campaign->id);
    }
}
