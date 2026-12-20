<?php

declare(strict_types=1);

namespace App\Services\Promises;

use DateTimeImmutable;
use App\Enums\Promises\DeadlineType;
use App\Models\Promises\PromiseRevision;
use App\Enums\Promises\DeadlineChangeKind;
use App\Models\Promises\PromiseDeadlineChange;
use Illuminate\Validation\ValidationException;

final class PromiseDeadlinePolicy
{
    /**
     * @param array<string, mixed> $proposal
     */
    public function validateChange(PromiseRevision $current, array $proposal): void
    {
        $before = $this->deadline($current);
        $after = $this->canonical($proposal['deadline']);
        if ($before === $after) {
            throw ValidationException::withMessages(['deadline' => 'The proposed deadline is unchanged.']);
        }
        if (DeadlineChangeKind::from($proposal['kind']) !== DeadlineChangeKind::Extension) {
            return;
        }

        if (! $this->isLater($before, $after)) {
            throw ValidationException::withMessages(['deadline' =>
                'An extension must move a stated deadline later. Relative deadlines must keep the same anchor date and unit for this comparison.',
            ]);
        }

        $statementOn = $current->getAttribute('statement_on')?->toDateString();
        $lastExtension = PromiseDeadlineChange::query()
            ->whereHas('revision', fn ($revision) => $revision->where('promise_id', $current->getAttribute('promise_id')))
            ->where('kind', DeadlineChangeKind::Extension->value)->max('announced_on');
        if (($statementOn !== null && $proposal['announced_on'] < $statementOn)
            || ($lastExtension !== null && $proposal['announced_on'] < $lastExtension)) {
            throw ValidationException::withMessages(['announced_on' => 'An extension cannot be announced before the promise or its previously recorded extension.']);
        }
    }

    /** @return array<string, mixed> */
    public function deadline(PromiseRevision $revision): array
    {
        return $this->canonical($revision->getAttribute('deadline_details') ?? [
            'type' => $revision->getAttribute('deadline_type')->value,
        ]);
    }

    /**
     * @param array<string, mixed> $deadline
     */
    public function matches(PromiseRevision $revision, array $deadline): bool
    {
        return $this->deadline($revision) === $this->canonical($deadline);
    }

    /**
     * @param array<string, mixed> $deadline
     * @return array<string, mixed>
     */
    private function canonical(array $deadline): array
    {
        $deadline = array_filter($deadline, static fn (mixed $value): bool => $value !== null);
        if (is_array($deadline['value'] ?? null)) {
            if ($deadline['type'] === DeadlineType::Relative->value && isset($deadline['value']['amount'])) {
                $deadline['value']['amount'] = (int) $deadline['value']['amount'];
            }
            ksort($deadline['value']);
        }
        ksort($deadline);

        return $deadline;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function isLater(array $before, array $after): bool
    {
        if (! isset($before['value'], $after['value'])) {
            return false;
        }

        if ($before['type'] === DeadlineType::Relative->value || $after['type'] === DeadlineType::Relative->value) {
            return $before['type'] === $after['type']
                && $before['value']['anchor_on'] === $after['value']['anchor_on']
                && $before['value']['unit'] === $after['value']['unit']
                && $after['value']['amount'] > $before['value']['amount'];
        }

        $oldEnd = $this->fixedEnd($before);
        $newEnd = $this->fixedEnd($after);

        return $oldEnd !== null && $newEnd !== null && $newEnd > $oldEnd;
    }

    /**
     * Comparison only, not a stored calendar date. The submitted precision and
     * source wording stay intact. Relative calendar arithmetic is out of scope.
     *
     * @param array<string, mixed> $deadline
     */
    private function fixedEnd(array $deadline): ?string
    {
        return match (DeadlineType::tryFrom($deadline['type'])) {
            DeadlineType::Exact => $deadline['value'],
            DeadlineType::Range => $deadline['value']['to'],
            DeadlineType::Month => (new DateTimeImmutable($deadline['value'].'-01'))->format('Y-m-t'),
            DeadlineType::Year => $deadline['value'].'-12-31',
            default => null,
        };
    }
}
