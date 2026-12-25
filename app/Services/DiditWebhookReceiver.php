<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use App\Models\User;
use Illuminate\Http\Request;
use App\Jobs\ProcessDiditWebhook;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Validator;
use App\Models\IdentityVerificationAttempt;

class DiditWebhookReceiver
{
    public function __construct(private readonly DiditWebhookSignature $signature, private readonly DiditLive $didit)
    {
    }

    public function receive(Request $request): void
    {
        $connection = config('queue.default');
        $driver = is_string($connection) ? config('queue.connections.'.$connection.'.driver') : null;
        abort_unless(config('identity-verification.didit.webhooks_enabled') === true
            && filled(config('identity-verification.didit.application_id')) && $this->didit->configured()
            && in_array($driver, ['database', 'redis', 'sqs', 'beanstalkd'], true), 503, 'didit_webhook_unavailable');
        $payload = $this->signature->verify($request);
        // Console test deliveries are not evidence about real sessions.
        if (strtolower((string) $request->header('X-Didit-Test-Webhook')) === 'true') {
            return;
        }
        if (! in_array($payload['webhook_type'] ?? null, ['status.updated', 'data.updated'], true)) {
            return;
        }

        $payload['workflow_id'] ??= data_get($payload, 'decision.workflow_id');
        Validator::make($payload, [
            'event_id' => ['required', 'uuid'], 'session_id' => ['required', 'uuid'],
            'application_id' => ['required', 'uuid'], 'workflow_id' => ['required', 'uuid'],
            'vendor_data' => ['required', 'uuid'], 'created_at' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', 'max:64'],
        ])->validate();
        abort_unless(($payload['environment'] ?? null) === 'live'
            && $payload['application_id'] === config('identity-verification.didit.application_id')
            && ($payload['session_kind'] ?? 'user') === 'user'
            && data_get($payload, 'decision.session_kind', 'user') === 'user'
            && ! isset($payload['business_session_id'])
            && (int) $payload['created_at'] <= now()->timestamp + 300, 400, 'didit_webhook_binding_invalid');

        $candidate = IdentityVerificationAttempt::query()->where('uuid', $payload['vendor_data'])->first();
        if ($candidate === null) {
            return;
        }
        $event = DB::transaction(function () use ($candidate, $payload): ?DiditWebhookEvent {
            // Grace-period callbacks still carry references needed for privacy
            // erasure, including legacy soft-deleted accounts. The worker keeps
            // its active-account guard and does not process their identity data.
            $user = User::withTrashed()->lockForUpdate()->find($candidate->user_id);
            if ($user === null) {
                return null;
            }
            $attempt = IdentityVerificationAttempt::query()->lockForUpdate()->find($candidate->id);
            if ($attempt === null) {
                return null;
            }
            abort_unless(
                $attempt->environment === 'live' && $attempt->provider === 'didit'
                && $attempt->workflow_id === $payload['workflow_id']
                && ($attempt->application_id === null || $attempt->application_id === $payload['application_id'])
                && ($attempt->provider_session_id === $payload['session_id']
                    || ($attempt->provider_session_id === null && $attempt->session_creation_started_at !== null)),
                400,
                'didit_webhook_binding_invalid'
            );

            $event = DiditWebhookEvent::query()->firstOrCreate(['event_id' => $payload['event_id']], [
                'attempt_id' => $attempt->id, 'session_id' => $payload['session_id'], 'application_id' => $payload['application_id'],
                'event_type' => $payload['webhook_type'], 'announced_status' => $payload['status'],
                'provider_updated_at' => Date::createFromTimestampUTC((int) $payload['created_at']),
                'received_at' => now(),
            ]);
            abort_unless($event->attempt_id === $attempt->id && $event->session_id === $payload['session_id']
                && $event->application_id === $payload['application_id']
                && $event->event_type === $payload['webhook_type'] && $event->announced_status === $payload['status']
                && $event->provider_updated_at->timestamp === (int) $payload['created_at'], 409, 'didit_webhook_event_conflict');

            return $event;
        });

        if ($event === null || $event->processed_at !== null) {
            return;
        }
        // Persist first. On a dispatch failure return non-2xx: Didit's retry
        // finds the same durable inbox row and can dispatch it again.
        try {
            dispatch(new ProcessDiditWebhook($event->id))->onConnection($connection);
        } catch (Throwable) {
            DiditWebhookEvent::query()->whereKey($event->id)->whereNull('processed_at')->update(['last_error_code' => 'queue_unavailable']);
            abort(503, 'didit_webhook_queue_unavailable');
        }
    }
}
