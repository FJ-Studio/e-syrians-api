<?php

declare(strict_types=1);

namespace Database\Factories\Promises;

use App\Enums\Promises\ContributionStatus;
use App\Models\Promises\PromiseContribution;
use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Promises\PromiseContributionRevision;

/** @extends Factory<PromiseContributionRevision> */
class PromiseContributionRevisionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'contribution_id' => PromiseContribution::factory(),
            'version' => 1,
            'payload' => [
                'original_title' => 'Fictional demonstration centre',
                'original_text' => 'A fictional institution promises to equip a demonstration centre.',
                'original_language' => 'en',
            ],
        ];
    }

    public function submitted(): static
    {
        return $this->state(fn (): array => [
            'contribution_id' => PromiseContribution::factory()->state(['status' => ContributionStatus::PendingReview]),
            'submitted_at' => now(),
        ]);
    }
}
