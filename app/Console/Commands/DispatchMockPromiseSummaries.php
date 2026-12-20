<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Jobs\RefreshMockPromiseSummary;
use App\Models\Promises\PromiseSummaryRefreshRequest;
use App\Services\Promises\MockPromiseSummaryProvider;

final class DispatchMockPromiseSummaries extends Command
{
    protected $signature = 'promises:refresh-summaries {--mock : Use local preview output only} {--limit=10 : Maximum versions to dispatch (1–25)}';

    protected $description = 'Dispatch due promise-summary previews in local or test environments';

    public function handle(): int
    {
        if (! $this->option('mock') || ! MockPromiseSummaryProvider::allowed()) {
            $this->error('Mock promise-summary refresh requires --mock and a local or test environment.');

            return self::FAILURE;
        }
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25]]);
        if ($limit === false) {
            $this->error('The limit must be between 1 and 25.');

            return self::FAILURE;
        }

        $due = PromiseSummaryRefreshRequest::query()->due(now())
            ->oldest('requested_at')->orderBy('public_version_id')->limit($limit)->pluck('public_version_id');
        foreach ($due as $publicVersionId) {
            dispatch(new RefreshMockPromiseSummary((int) $publicVersionId));
        }
        $this->info('Due versions considered: '.$due->count().'.');

        return self::SUCCESS;
    }
}
