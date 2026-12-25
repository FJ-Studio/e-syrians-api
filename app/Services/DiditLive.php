<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Illuminate\Http\Client\Response;
use App\Exceptions\DiditDecisionDeferred;
use App\Exceptions\DiditSessionCreateRejected;
use Illuminate\Http\Client\ConnectionException;

class DiditLive extends DiditSandbox
{
    public function configured(): bool
    {
        return filled($this->key()) && filled($this->workflow())
            && $this->key() !== config('identity-sandbox.api_key')
            && $this->workflow() !== config('identity-sandbox.workflow_id');
    }

    /** @return array{id: string, url: string} */
    public function create(string $attempt, string $locale): array
    {
        $session = $this->createSession($attempt, $locale);
        // The create response does not declare the provider environment.
        // Confirm it using the authenticated decision endpoint before opening it.
        $this->decision($session['id'], $attempt);

        return $session;
    }

    /**
     * The wallet persists these references before validating the decision, so
     * a decision timeout cannot lose the only pointer needed for privacy erasure.
     * This method does not authorize opening the returned URL.
     *
     * @return array{id: string, url: string}
     */
    public function createSession(string $attempt, string $locale): array
    {
        abort_unless(app()->environment('production', 'testing'), 503, 'identity_live_unavailable');

        return parent::create($attempt, $locale);
    }

    protected function rejectCreate(Response $response): never
    {
        // Only explicit refusals with no returned session can release a create
        // intent. Timeouts, state conflicts, 5xx and malformed successes remain
        // ambiguous: they may already have created the remote session.
        if (in_array($response->status(), [400, 401, 402, 403, 404, 405, 415, 422, 429], true)
            && $response->json('session_id') === null) {
            $retryAfter = null;
            if ($response->status() === 429) {
                $header = $response->header('Retry-After');
                $retryAfter = strlen($header) <= 6 && ctype_digit($header)
                    ? max(1, min(86400, (int) $header)) : 60;
            }

            throw new DiditSessionCreateRejected($response->status(), $retryAfter);
        }

        parent::rejectCreate($response);
    }

    /** @return array{status: string, url: ?string, metadata: array<string, mixed>, identity: ?array<string, mixed>} */
    public function observation(string $session, string $attempt, string $workflow, ?string $documentNode = null, ?string $identityNode = null): array
    {
        $data = $this->decisionData($session, $attempt, $workflow);
        $status = $data['status'] ?? null;
        abort_unless(is_string($status) && trim($status) !== '' && strlen($status) <= 64, 502, 'identity_sandbox_provider_status_unknown');

        $url = $data['session_url'] ?? null;
        $parts = is_string($url) ? parse_url($url) : false;
        $safeUrl = is_string($url) && is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'verify.didit.me'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && filter_var($url, FILTER_VALIDATE_URL) !== false;

        // Discard photos/reports. Matching, when separately enabled, receives
        // only allowlisted claims from the same authenticated decision.
        return ['status' => $status, 'url' => $safeUrl ? $url : null,
            'metadata' => DiditDecisionMetadata::extract($data, $documentNode),
            'identity' => IdentityVerificationMatching::enabled() ? DiditIdentityEvidence::extract($data, $identityNode ?? $documentNode) : null];
    }

    public function erase(string $session): void
    {
        try {
            $response = $this->client()->delete("session/{$session}/delete/", [
                'deletion_instruction' => 'privacy_erasure',
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Didit privacy erasure did not complete.');
        }
        if (! $response->successful() && ! $response->notFound()) {
            throw new RuntimeException('Didit privacy erasure did not complete.');
        }
    }

    protected function requestDecision(string $session): Response
    {
        if (! IdentityVerificationReconciliation::enabled()) {
            return parent::requestDecision($session);
        }
        $budget = resolve(DiditDecisionBudget::class);
        $budget->reserve();
        $response = parent::requestDecision($session);
        if ($response->status() === 429) {
            $header = $response->header('Retry-After');
            $seconds = strlen($header) <= 9 && ctype_digit($header) ? max(1, (int) $header) : 60;
            $budget->defer($seconds);
            throw new DiditDecisionDeferred($seconds);
        }

        return $response;
    }

    public function eraseCandidate(string $session, string $attempt, string $workflow): void
    {
        $response = $this->requestDecision($session);
        if ($response->notFound()) {
            return;
        }
        // Inbox-only references have not yet been confirmed by the worker.
        // Never delete a session merely because a webhook named this account.
        $this->validateDecision($response, $session, $attempt, $workflow);
        $this->erase($session);
    }

    protected function key(): mixed
    {
        return config('identity-verification.didit.key');
    }

    protected function workflow(): mixed
    {
        return config('identity-verification.didit.workflow');
    }

    protected function sessionOptions(): array
    {
        return [];
    }

    protected function acceptsEnvironment(mixed $environment): bool
    {
        return $environment === 'live';
    }
}
