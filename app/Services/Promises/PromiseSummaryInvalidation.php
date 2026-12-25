<?php

declare(strict_types=1);

namespace App\Services\Promises;

use Illuminate\Support\Facades\DB;
use App\Enums\Promises\SummaryStatus;
use App\Models\Promises\PromiseSummary;
use Illuminate\Database\Eloquent\Builder;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseSummaryRefreshRequest;

final class PromiseSummaryInvalidation
{
    /** Caller holds the promise lock and is changing its public head in this transaction. */
    public function through(PromisePublicVersion $previousHead): void
    {
        // Discard potentially misleading generated text, not the audited
        // original material. No dependency index exists for historical summaries.
        $previousVersions = static fn (Builder $versions) => $versions
            ->where('promise_id', $previousHead->getAttribute('promise_id'))
            ->where('version', '<=', $previousHead->getAttribute('version'));

        PromiseSummary::query()->whereHas('publicVersion', $previousVersions)->update([
            'status' => SummaryStatus::Unavailable->value,
            'invalidated_at' => DB::raw('COALESCE(invalidated_at, CURRENT_TIMESTAMP)'),
            'text' => null,
        ]);
        PromiseSummaryRefreshRequest::query()->whereHas('publicVersion', $previousVersions)
            ->whereNull('cancelled_at')->update(['cancelled_at' => now()]);
    }
}
