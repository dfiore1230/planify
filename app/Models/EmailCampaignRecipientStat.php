<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class EmailCampaignRecipientStat extends Model
{
    protected $fillable = [
        'campaign_id',
        'targeted_count',
        'suppressed_count',
        'provider_accepted_count',
        'delivered_count',
        'bounced_count',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(EmailCampaign::class, 'campaign_id');
    }

    public static function recalculate(int $campaignId): self
    {
        return DB::transaction(function () use ($campaignId) {
            EmailCampaign::query()->whereKey($campaignId)->lockForUpdate()->firstOrFail();
            $recipients = EmailCampaignRecipient::query()->where('campaign_id', $campaignId);

            return self::query()->updateOrCreate(['campaign_id' => $campaignId], [
                'targeted_count' => (clone $recipients)->count(),
                'suppressed_count' => (clone $recipients)->where('status', EmailCampaignRecipient::STATUS_SUPPRESSED)->count(),
                'provider_accepted_count' => (clone $recipients)->where(function ($query) {
                    $query->whereIn('status', [
                        EmailCampaignRecipient::STATUS_ACCEPTED,
                        EmailCampaignRecipient::STATUS_BOUNCED,
                        EmailCampaignRecipient::STATUS_COMPLAINT,
                    ])->orWhereNotNull('sent_at');
                })->count(),
                'bounced_count' => (clone $recipients)->whereNotNull('bounced_at')->count(),
            ]);
        });
    }
}
