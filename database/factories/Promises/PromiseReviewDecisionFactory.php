<?php

declare(strict_types=1);

namespace Database\Factories\Promises;

use App\Models\User;
use App\Enums\Promises\ReviewOutcome;
use App\Models\Promises\PromiseReviewDecision;
use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Promises\PromiseContributionRevision;

/** @extends Factory<PromiseReviewDecision> */
class PromiseReviewDecisionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'contribution_revision_id' => PromiseContributionRevision::factory()->submitted(),
            'reviewed_by' => User::factory(),
            'outcome' => ReviewOutcome::Approve,
            'decided_at' => now(),
        ];
    }
}
