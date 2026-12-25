<?php

declare(strict_types=1);

namespace App\Services\Promises;

use Closure;
use Throwable;
use LogicException;
use Illuminate\Support\Str;
use App\Enums\Promises\SummaryLocale;
use App\Enums\Promises\SummaryStatus;
use App\Models\Promises\PromiseSummary;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseSummaryRefreshRequest;

final class PromiseSummaryRefresher
{
    public const int MAX_ATTEMPTS = 3;

    private const int LEASE_SECONDS = 120;

    public function refresh(int $publicVersionId, PromiseSummaryProvider $provider): void
    {
        $request = PromiseSummaryRefreshRequest::query()->due(now())->find($publicVersionId);
        if ($request === null) {
            return;
        }
        $token = (string) Str::uuid();
        $input = $this->claim($request, $token);
        if ($input === null) {
            return;
        }

        if (! PromiseSummaryRefreshRequest::query()->ready()->whereKey($publicVersionId)
            ->where('lease_token', $token)->where('lease_expires_at', '>', now())->exists()) {
            return;
        }

        try {
            $result = $provider->generate($input);
        } catch (Throwable) {
            // Provider errors may include private payload or credential information.
            $result = null;
        }

        $this->withLease($request, $token, function (PromisePublicVersion $head, PromiseSummaryRefreshRequest $locked) use ($input, $result): void {
            if ($result === null) {
                $this->failPending($head);
            } else {
                $generatedAt = now();
                foreach ($result->texts as $language => $text) {
                    $summary = $head->summaries()->firstOrNew(['language' => $language]);
                    $this->saveSummary($summary, $input, $language, [
                        'status' => SummaryStatus::Current,
                        'text' => $text,
                        'model_identifier' => $result->modelIdentifier,
                        'generated_at' => $generatedAt,
                    ]);
                }
            }

            $attempts = $locked->getAttribute('attempts');
            $retry = $result === null && $attempts < self::MAX_ATTEMPTS;
            $this->save($locked, [
                'detected_language' => $result !== null && $result->modelIdentifier !== MockPromiseSummaryProvider::MODEL_IDENTIFIER
                    ? $result->detectedLanguage : null,
                'lease_token' => null,
                'lease_expires_at' => null,
                'finished_at' => $retry ? null : now(),
                'next_attempt_at' => $retry ? now()->addMinutes($attempts) : null,
            ]);
        });
    }

    private function claim(PromiseSummaryRefreshRequest $request, string $token): ?PromiseSummaryInput
    {
        $claim = null;
        $current = $request->withCurrentPublication(function (PromisePublicVersion $head, PromiseSummaryRefreshRequest $locked) use ($token, &$claim): void {
            $claim = null;
            $now = now();
            if (! $locked->canClaim($now)) {
                return;
            }
            $attempts = $locked->getAttribute('attempts');
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->failPending($head);
                $this->finish($locked);

                return;
            }

            $input = PromiseSummaryInput::capture($head);
            if ($input === null || $head->summaries()->whereNotNull('invalidated_at')->exists()) {
                $this->finish($locked);

                return;
            }

            foreach (SummaryLocale::cases() as $locale) {
                $summary = $head->summaries()->firstOrNew(['language' => $locale->value]);
                $this->saveSummary($summary, $input, $locale->value, [
                    'status' => SummaryStatus::Pending,
                    'text' => null,
                    'model_identifier' => null,
                    'generated_at' => null,
                ]);
            }

            $this->save($locked, [
                'attempts' => $attempts + 1,
                'next_attempt_at' => null,
                'lease_token' => $token,
                'lease_expires_at' => $now->addSeconds(self::LEASE_SECONDS),
            ]);
            $claim = $input;
        });

        return $current ? $claim : null;
    }

    /**
     * @param Closure(PromisePublicVersion, PromiseSummaryRefreshRequest): void $effect
     */
    private function withLease(PromiseSummaryRefreshRequest $request, string $token, Closure $effect): void
    {
        $request->withCurrentPublication(static function (PromisePublicVersion $head, PromiseSummaryRefreshRequest $locked) use ($token, $effect): void {
            if ($locked->holdsLease($token, now())) {
                $effect($head, $locked);
            }
        });
    }

    private function failPending(PromisePublicVersion $head): void
    {
        $head->summaries()->where('status', SummaryStatus::Pending->value)
            ->whereNull('invalidated_at')->update(['status' => SummaryStatus::Failed->value, 'text' => null]);
    }

    /** @param array<string, mixed> $changes */
    private function saveSummary(PromiseSummary $summary, PromiseSummaryInput $input, string $language, array $changes): void
    {
        if ($summary->getAttribute('invalidated_at') !== null || ! $summary->forceFill($changes + [
            'input_fingerprint' => $input->fingerprint($language),
            'policy_version' => PromiseSummaryInput::POLICY_VERSION,
            'updates_total' => $input->updatesTotal,
            'updates_included' => $input->updatesIncluded,
        ])->save()) {
            throw new LogicException('The localized summary was not saved.');
        }
    }

    private function finish(PromiseSummaryRefreshRequest $request): void
    {
        $this->save($request, ['finished_at' => now(), 'next_attempt_at' => null, 'lease_token' => null, 'lease_expires_at' => null]);
    }

    /** @param array<string, mixed> $changes */
    private function save(PromiseSummaryRefreshRequest $request, array $changes): void
    {
        if (! $request->forceFill($changes)->save()) {
            throw new LogicException('The summary refresh checkpoint was not saved.');
        }
    }
}
