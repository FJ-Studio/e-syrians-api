<?php

declare(strict_types=1);

namespace Database\Factories\Promises;

use App\Models\User;
use App\Enums\Promises\ContributionKind;
use App\Models\Promises\PromiseContribution;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PromiseContribution> */
class PromiseContributionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => ContributionKind::Promise,
            'submitted_by' => User::factory(),
        ];
    }
}
