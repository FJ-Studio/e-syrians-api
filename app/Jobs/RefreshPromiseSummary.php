<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use App\Services\Promises\PromiseSummaryRefresher;
use App\Services\Promises\MockPromiseSummaryProvider;
use App\Services\Promises\OpenAiPromiseSummaryProvider;

/** The queue contains only the version ID and mode, never a prompt or result. */
final class RefreshPromiseSummary implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1; // Durable retries are owned by the refresh record.

    public int $timeout = 50;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $publicVersionId, public readonly bool $mock = false)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->publicVersionId;
    }

    public function handle(PromiseSummaryRefresher $refresher): void
    {
        if ($this->mock) {
            if (MockPromiseSummaryProvider::allowed() && ! OpenAiPromiseSummaryProvider::enabled()) {
                $refresher->refresh($this->publicVersionId, resolve(MockPromiseSummaryProvider::class));
            }

            return;
        }
        if (OpenAiPromiseSummaryProvider::enabled()) {
            $refresher->refresh($this->publicVersionId, resolve(OpenAiPromiseSummaryProvider::class));
        }
    }
}
