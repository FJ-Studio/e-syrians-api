<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use RuntimeException;
use App\Models\DiditWebhookEvent;

class DiditWebhookProcessor
{
    public function __construct(private readonly IdentityVerificationDecisionSync $decisions)
    {
    }

    public function process(int $eventId): void
    {
        $candidate = DiditWebhookEvent::query()->find($eventId);
        if ($candidate === null || $candidate->processed_at !== null) {
            return;
        }

        try {
            $this->decisions->sync($candidate->attempt_id, 'webhook', $candidate->id);
        } catch (Throwable) {
            // Do not put provider reports or raw exceptions into failed-job logs.
            DiditWebhookEvent::query()->whereKey($eventId)->whereNull('processed_at')->update(['last_error_code' => 'decision_observation_failed']);
            throw new RuntimeException('Didit decision observation could not be recorded.');
        }
    }
}
