<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Jobs\RefreshPromiseSummary;
use App\Models\Promises\PromiseSummaryRefreshRequest;
use App\Services\Promises\MockPromiseSummaryProvider;
use App\Services\Promises\OpenAiPromiseSummaryProvider;

final class DispatchPromiseSummaries extends Command
{
    protected $signature = 'promises:refresh-summaries {--mock : Use local preview output only} {--limit=10 : Maximum versions to dispatch (1–25)}';

    protected $description = 'Dispatch queued language detection and summaries for due public versions';

    public function handle(): int
    {
        $mock = (bool) $this->option('mock');
        $live = OpenAiPromiseSummaryProvider::enabled();
        if ($mock ? (! MockPromiseSummaryProvider::allowed() || $live) : ! $live) {
            $this->error($mock
                ? 'Mock promise summaries require local or testing with the OpenAI provider inactive.'
                : 'OpenAI promise summaries are disabled or unconfigured. Use --mock for a local preview.');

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
            dispatch(new RefreshPromiseSummary((int) $publicVersionId, $mock));
        }
        $this->info('Due versions considered: '.$due->count().'.');

        return self::SUCCESS;
    }
}
