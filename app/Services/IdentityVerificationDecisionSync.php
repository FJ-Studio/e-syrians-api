<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use InvalidArgumentException;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;

class IdentityVerificationDecisionSync
{
    public function __construct(private readonly DiditLive $didit)
    {
    }

    /**
     * Observe an existing attempt; gated lifecycle writes are private, not badge/fund grants.
     * Reconciliation may call this later; no scheduler is enabled here.
     *
     * @return ?string The authenticated raw status, or null for an ignored attempt/event.
     */
    public function sync(int $attemptId, string $source, ?int $eventId = null): ?string
    {
        if (! in_array($source, ['manual_refresh', 'webhook', 'reconciliation'], true)
            || (($source === 'webhook') !== ($eventId !== null))) {
            throw new InvalidArgumentException('Invalid verification decision sync source.');
        }

        $candidate = IdentityVerificationAttempt::query()->find($attemptId);
        if ($candidate === null) {
            return null;
        }

        return DB::transaction(function () use ($candidate, $source, $eventId): ?string {
            // Same lock order as live start, manual refresh and account deletion.
            // Serialize the bounded GET as well as apply: a slow, earlier fetch
            // must not overwrite a newer decision from another entry point.
            $user = User::query()->lockForUpdate()->find($candidate->user_id);
            $credit = IdentityVerificationCredit::query()->lockForUpdate()->find($candidate->credit_id);
            $attempt = IdentityVerificationAttempt::query()->lockForUpdate()->find($candidate->id);
            $event = $eventId === null ? null : DiditWebhookEvent::query()->lockForUpdate()->find($eventId);
            if ($eventId !== null && ($event === null || $event->processed_at !== null)) {
                return null;
            }
            if ($event !== null && $event->attempt_id !== $candidate->id) {
                // A caller cannot consume an inbox row belonging to another attempt.
                return null;
            }

            $session = $event->session_id ?? $attempt?->provider_session_id;
            if ($user === null || $user->hasPendingDeletion() || $credit === null || $attempt === null
                || $credit->owner_id !== $user->id || $attempt->user_id !== $user->id || $attempt->credit_id !== $credit->id
                || $credit->attempt_uuid !== $attempt->uuid || $session === null
                || ($credit->provider_session_id !== null && $credit->provider_session_id !== $session)
                || $attempt->environment !== 'live' || $attempt->provider !== 'didit' || $attempt->workflow_id === null
                || ($attempt->provider_session_id === null && $attempt->session_creation_started_at === null)
                || ($attempt->provider_session_id !== null && $attempt->provider_session_id !== $session)
                || ($event !== null && (($attempt->application_id !== null && $attempt->application_id !== $event->application_id)
                    || ($attempt->provider_updated_at !== null && $event->provider_updated_at->lt($attempt->provider_updated_at))))) {
                $event?->forceFill(['status' => 'ignored', 'processed_at' => now()])->save();

                return null;
            }

            $observation = $this->didit->observation(
                $session,
                $attempt->uuid,
                $attempt->workflow_id,
                $attempt->document_expiry_node_id,
                $attempt->identity_document_node_id
            );
            $observedAt = now();
            $revision = $attempt->decision_revision + 1;
            $attempt->forceFill([
                ...$observation['metadata'],
                ...($observation['identity'] ?? []),
                'decision_revision' => $revision,
                'identity_evidence_revision' => $observation['identity'] !== null ? $revision : $attempt->identity_evidence_revision,
                'provider_session_id' => $session,
                'application_id' => $attempt->application_id ?? $event?->application_id,
                'provider_status' => $observation['status'],
                // A poll's wall clock is not a provider revision. Only a signed
                // event may advance this watermark; polling preserves it.
                'provider_updated_at' => $event->provider_updated_at ?? $attempt->provider_updated_at,
                'last_synced_at' => $observedAt,
                'approved_at' => $attempt->approved_at ?? ($observation['status'] === 'Approved' ? $observedAt : null),
            ]);
            $changed = $attempt->isDirty(['provider_status', ...array_keys($observation['metadata'])]);
            if (IdentityVerificationReconciliation::enabled()) {
                $attempt->forceFill([
                    'reconciliation_due_at' => now()->addSeconds(IdentityVerificationReconciliation::interval($observation['status'])),
                    'reconciliation_failures' => 0, 'reconciliation_last_error_code' => null,
                    'reconciliation_lease_token' => null, 'reconciliation_lease_expires_at' => null,
                ]);
            }
            $attempt->save();
            // Recover uncertain creation only from the authenticated session.
            // This never changes a credit's status, owner or financial ledger.
            if ($credit->status === 'creating' && $credit->provider_session_id === null) {
                $credit->forceFill(['provider_session_id' => $session, 'provider_url' => $observation['url']])->save();
            }
            // Metadata corrections are auditable even without a status change.
            // Repeated identical observations still only refresh freshness.
            $lastAuthenticated = $attempt->statusChanges()->whereIn('source', ['manual_refresh', 'webhook', 'reconciliation'])
                ->reorder()->latest('observed_at')->orderByDesc('id')->first(['provider_status', 'provider_decision']);
            if ($changed || $lastAuthenticated === null || $lastAuthenticated->provider_status !== $observation['status']
                || $lastAuthenticated->provider_decision !== $attempt->providerDecision()) {
                $attempt->statusChanges()->create([
                    ...$observation['metadata'],
                    'provider_status' => $observation['status'], 'source' => $source,
                    'provider_decision' => $attempt->providerDecision(),
                    'provider_updated_at' => $event?->provider_updated_at, 'observed_at' => $observedAt,
                ]);
            }
            // History must precede selection: first-observed identity expiry is
            // an established basis even when its approval was never seen here.
            resolve(IdentityVerificationBindingLifecycle::class)->observed($user, $attempt, $source);
            $event?->forceFill(['status' => 'processed', 'processed_at' => $observedAt, 'last_error_code' => null])->save();

            return $observation['status'];
        });
    }
}
