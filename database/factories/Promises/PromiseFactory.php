<?php

declare(strict_types=1);

namespace Database\Factories\Promises;

use App\Models\User;
use App\Models\Promises\Promise;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Promise> */
class PromiseFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['submitted_by' => User::factory()];
    }
}
