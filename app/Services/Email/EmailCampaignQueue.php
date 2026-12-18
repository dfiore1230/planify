<?php

namespace App\Services\Email;

use App\Jobs\SendEmailCampaignJob;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class EmailCampaignQueue
{
    public function validate(?CarbonInterface $scheduledAt): void
    {
        $connection = config('queue.default');
        $driver = config("queue.connections.{$connection}.driver");

        if (! is_string($driver) || $driver === 'null') {
            throw ValidationException::withMessages([
                'scheduled_at' => 'The configured queue is unavailable or discards jobs and cannot send campaigns.',
            ]);
        }

        if ($driver === 'sync' && $scheduledAt?->isFuture()) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Future campaigns require a queue that supports delayed jobs.',
            ]);
        }
    }

    public function dispatch(int $campaignId, ?CarbonInterface $scheduledAt = null): void
    {
        $job = new SendEmailCampaignJob($campaignId);
        if ($scheduledAt !== null) {
            $job->delay($scheduledAt);
        }

        try {
            Bus::dispatch($job);
        } catch (\Throwable $exception) {
            Log::error('Email campaign queue dispatch failed; reconcile before retrying', [
                'campaign_id' => $campaignId,
                'error' => $exception->getMessage(),
            ]);
            throw $exception;
        }
    }
}
