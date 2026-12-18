<?php

namespace App\Services\Email;

use Illuminate\Support\Arr;

class EmailProviderWebhookResult
{
    public array $bounces;
    public array $complaints;
    public array $unsubscribes;
    public ?string $replayKey;

    public function __construct(array $bounces = [], array $complaints = [], array $unsubscribes = [], ?string $replayKey = null)
    {
        $this->bounces = $bounces;
        $this->complaints = $complaints;
        $this->unsubscribes = $unsubscribes;
        $this->replayKey = $replayKey;
    }

    public static function eventReplayKey(string $provider, array $event): string
    {
        return hash('sha256', $provider . ':' . json_encode(Arr::sortRecursive($event), JSON_THROW_ON_ERROR));
    }
}
