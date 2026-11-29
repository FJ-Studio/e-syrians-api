<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use App\Models\User;
use RuntimeException;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;

class DiditWebhookProcessor
{
    public function __construct(private readonly DiditLive $didit)
    {
    }

    public function process(int $eventId): void
    {
        $candidate = DiditWebhookEvent::query()->with('attempt')->find($eventId);
        if ($candidate === null || $candidate->attempt === null || $candidate->processed_at !== null) {
            return;
        }

        try {
            DB::transaction(function () use ($candidate): void {
                // Same lock order as live start and account deletion. Holding
                // the lock through the bounded GET serializes fetch + apply,
                // including different jobs for the same account/session.
                $user = User::query()->lockForUpdate()->find($candidate->attempt->user_id);
                $credit = IdentityVerificationCredit::query()->lockForUpdate()->find($candidate->attempt->credit_id);
                $attempt = IdentityVerificationAttempt::query()->lockForUpdate()->find($candidate->attempt_id);
                $event = DiditWebhookEvent::query()->lockForUpdate()->find($candidate->id);
                if ($event === null || $event->processed_at !== null) {
                    return;
                }
                if ($user === null || $user->hasPendingDeletion() || $credit === null || $attempt === null
                    || $credit->owner_id !== $user->id || $attempt->user_id !== $user->id
                    || $credit->attempt_uuid !== $attempt->uuid
                    || ($credit->provider_session_id !== null && $credit->provider_session_id !== $event->session_id)
                    || $attempt->environment !== 'live' || $attempt->provider !== 'didit'
                    || $attempt->workflow_id === null
                    || ($attempt->application_id !== null && $attempt->application_id !== $event->application_id)
                    || ($attempt->provider_session_id === null && $attempt->session_creation_started_at === null)
                    || ($attempt->provider_session_id !== null && $attempt->provider_session_id !== $event->session_id)
                    || ($attempt->provider_updated_at !== null && $event->provider_updated_at->lt($attempt->provider_updated_at))) {
                    $event->forceFill(['status' => 'ignored', 'processed_at' => now()])->save();

                    return;
                }

                $observation = $this->didit->observation($event->session_id, $attempt->uuid, $attempt->workflow_id);
                $attempt->forceFill([
                    'provider_session_id' => $event->session_id,
                    'application_id' => $attempt->application_id ?? $event->application_id,
                    'provider_status' => $observation['status'],
                    'provider_updated_at' => $event->provider_updated_at,
                    'last_synced_at' => now(),
                    'approved_at' => $attempt->approved_at ?? ($observation['status'] === 'Approved' ? now() : null),
                ])->save();
                // Recover an uncertain create only after authenticating the
                // decision. Never change the credit's status or its owner.
                if ($credit->status === 'creating' && $credit->provider_session_id === null) {
                    $credit->forceFill(['provider_session_id' => $event->session_id, 'provider_url' => $observation['url']])->save();
                }
                $attempt->statusChanges()->create([
                    'provider_status' => $observation['status'], 'source' => 'webhook',
                    'provider_updated_at' => $event->provider_updated_at, 'observed_at' => now(),
                ]);
                $event->forceFill(['status' => 'processed', 'processed_at' => now(), 'last_error_code' => null])->save();
            });
        } catch (Throwable) {
            // Do not put provider reports or raw exceptions into failed-job logs.
            DiditWebhookEvent::query()->whereKey($eventId)->whereNull('processed_at')->update(['last_error_code' => 'decision_observation_failed']);
            throw new RuntimeException('Didit decision observation could not be recorded.');
        }
    }
}
