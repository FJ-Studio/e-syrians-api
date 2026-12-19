<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\User;
use App\Enums\Promises\ReviewOutcome;
use App\Models\Promises\PromiseContribution;

interface PromiseEditorialServiceContract
{
    /** @param array<string, string|null> $resolutions */
    public function decide(
        User $editor,
        string $uuid,
        int $expectedVersion,
        ReviewOutcome $outcome,
        ?string $reason,
        array $resolutions,
    ): PromiseContribution;
}
