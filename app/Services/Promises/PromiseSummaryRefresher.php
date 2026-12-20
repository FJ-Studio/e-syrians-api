<?php

declare(strict_types=1);

namespace App\Services\Promises;

use Closure;
use Throwable;
use LogicException;
use Illuminate\Support\Str;
use App\Enums\Promises\SummaryLocale;
use App\Enums\Promises\SummaryStatus;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseSummaryRefreshRequest;

final class PromiseSummaryRefresher
{
    public const int MAX_ATTEMPTS = 3;

    private const int LEASE_SECONDS = 120;

    private const int MAX_SUMMARY_CHARACTERS = 2000;

    public function refresh(int $publicVersionId, PromiseSummaryProvider $provider): void
    {
        $request = PromiseSummaryRefreshRequest::query()->due(now())->find($publicVersionId);
        if ($request === null) {
            return;
        }
        $token = (string) Str::uuid();
        $claim = $this->claim($request, $token);
        if ($claim === null) {
            return;
        }

        $failed = false;
        foreach ($claim['locales'] as $locale) {
            // A stale job may be delivered after a newer approval or a takedown.
            if (! PromiseSummaryRefreshRequest::query()->ready()->whereKey($publicVersionId)
                ->where('lease_token', $token)->where('lease_expires_at', '>', now())->exists()) {
                return;
            }
            $input = $claim['input'];
            $result = $this->generate($provider, $input, $locale);
            $failed = $failed || $result === null;
            if (! $this->withLease($request, $token, static function (PromisePublicVersion $head) use ($locale, $input, $result): void {
                $written = $head->summaries()->where('language', $locale->value)
                    ->where('input_fingerprint', $input->fingerprint($locale))
                    ->where('status', SummaryStatus::Pending->value)->whereNull('invalidated_at')->update([
                        'status' => $result === null ? SummaryStatus::Failed->value : SummaryStatus::Current->value,
                        'text' => $result?->text,
                        'model_identifier' => $result?->modelIdentifier,
                        'generated_at' => $result === null ? null : now(),
                    ]);
                if ($written !== 1) {
                    throw new LogicException('The claimed localized summary was not updated.');
                }
            })) {
                return;
            }
        }

        $this->withLease($request, $token, function (PromisePublicVersion $head, PromiseSummaryRefreshRequest $locked) use ($failed): void {
            $attempts = $locked->getAttribute('attempts');
            $retry = $failed && $attempts < self::MAX_ATTEMPTS;
            $this->save($locked, [
                'lease_token' => null,
                'lease_expires_at' => null,
                'finished_at' => $retry ? null : now(),
                'next_attempt_at' => $retry ? now()->addMinutes($attempts) : null,
            ]);
        });
    }

    /** @return array{input: PromiseSummaryInput, locales: list<SummaryLocale>}|null */
    private function claim(PromiseSummaryRefreshRequest $request, string $token): ?array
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
                // A crashed last attempt may have left some locales pending.
                $head->summaries()->where('status', SummaryStatus::Pending->value)
                    ->whereNull('invalidated_at')->update(['status' => SummaryStatus::Failed->value, 'text' => null]);
                $this->finish($locked);

                return;
            }

            $input = PromiseSummaryInput::capture($head);
            if ($input === null) {
                $this->finish($locked);

                return;
            }

            $locales = [];
            foreach (SummaryLocale::cases() as $locale) {
                $hash = $input->fingerprint($locale);
                $summary = $head->summaries()->firstOrNew(['language' => $locale->value]);
                if ($summary->getAttribute('invalidated_at') !== null
                    || ($summary->getAttribute('status') === SummaryStatus::Current
                        && $summary->getAttribute('input_fingerprint') === $hash
                        && $summary->getAttribute('text') !== null)) {
                    continue;
                }
                $summary->forceFill([
                    'status' => SummaryStatus::Pending,
                    'text' => null,
                    'input_fingerprint' => $hash,
                    'policy_version' => PromiseSummaryInput::POLICY_VERSION,
                    'model_identifier' => null,
                    'generated_at' => null,
                    'updates_total' => $input->updatesTotal,
                    'updates_included' => $input->updatesIncluded,
                ]);
                if (! $summary->save()) {
                    throw new LogicException('The pending localized summary was not saved.');
                }
                $locales[] = $locale;
            }
            if ($locales === []) {
                $this->finish($locked);

                return;
            }

            $this->save($locked, [
                'attempts' => $attempts + 1,
                'next_attempt_at' => null,
                'lease_token' => $token,
                'lease_expires_at' => $now->addSeconds(self::LEASE_SECONDS),
            ]);
            $claim = ['input' => $input, 'locales' => $locales];
        });

        return $current ? $claim : null;
    }

    /**
     * @param Closure(PromisePublicVersion, PromiseSummaryRefreshRequest): void $effect
     */
    private function withLease(PromiseSummaryRefreshRequest $request, string $token, Closure $effect): bool
    {
        $applied = false;
        $current = $request->withCurrentPublication(static function (PromisePublicVersion $head, PromiseSummaryRefreshRequest $locked) use ($token, $effect, &$applied): void {
            $applied = $locked->holdsLease($token, now());
            if ($applied) {
                $effect($head, $locked);
            }
        });

        return $current && $applied;
    }

    private function generate(PromiseSummaryProvider $provider, PromiseSummaryInput $input, SummaryLocale $locale): ?PromiseSummaryResult
    {
        try {
            $result = $provider->generate($input, $locale);
            $text = trim($result->text);
            if ($text !== '' && mb_check_encoding($text, 'UTF-8') && mb_strlen($text) <= self::MAX_SUMMARY_CHARACTERS
                && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,119}\z/', $result->modelIdentifier) === 1) {
                return new PromiseSummaryResult($text, $result->modelIdentifier);
            }
        } catch (Throwable) {
            // Do not store or log provider errors: payloads can contain source
            // text and, in a future provider, configuration or credentials.
        }

        return null;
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
