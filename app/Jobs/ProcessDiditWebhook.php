<?php

declare(strict_types=1);

namespace App\Jobs;

use Throwable;
use Illuminate\Bus\Queueable;
use App\Models\DiditWebhookEvent;
use App\Services\DiditWebhookProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class ProcessDiditWebhook implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public readonly int $eventId)
    {
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 60, 300, 900];
    }

    public function handle(DiditWebhookProcessor $processor): void
    {
        $processor->process($this->eventId);
    }

    public function failed(?Throwable $exception): void
    {
        DiditWebhookEvent::query()->whereKey($this->eventId)->whereNull('processed_at')
            ->update(['last_error_code' => 'retries_exhausted']);
    }
}
