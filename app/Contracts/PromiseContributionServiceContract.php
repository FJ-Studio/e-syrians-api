<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\User;
use App\Enums\Promises\ContributionKind;
use App\Models\Promises\PromiseContribution;

interface PromiseContributionServiceContract
{
    /** @param array<string, mixed> $input */
    public function create(User $actor, ContributionKind $kind, array $input): PromiseContribution;

    /** @param array<string, mixed> $input */
    public function createDirectoryProposal(User $actor, array $input): PromiseContribution;

    /** @param array<string, mixed> $input */
    public function addTimelineUpdate(User $actor, string $promiseUuid, array $input): PromiseContribution;

    /** @param array<string, mixed> $input */
    public function stageDeadlineRevision(User $actor, string $promiseUuid, int $expectedPublicVersion, array $input): PromiseContribution;

    /** @param array<string, mixed> $input */
    public function stageAssessment(User $actor, string $promiseUuid, int $expectedPublicVersion, array $input): PromiseContribution;

    /** @param array<string, mixed> $changes */
    public function edit(User $actor, string $uuid, int $expectedVersion, array $changes, bool $editorial = false): PromiseContribution;

    public function submit(User $actor, string $uuid, int $expectedVersion): PromiseContribution;
}
