<?php

declare(strict_types=1);

namespace App\Jobs;

use Throwable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use App\Services\IdentityVerificationDecisionSync;
use App\Services\IdentityVerificationReconciliation;

class ReconcileIdentityVerification implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $attemptId, public readonly string $leaseToken)
    {
    }

    public function handle(IdentityVerificationReconciliation $reconciliation, IdentityVerificationDecisionSync $decisions): void
    {
        $reconciliation->run($this->attemptId, $this->leaseToken, $decisions);
    }

    public function failed(?Throwable $exception): void
    {
        if (IdentityVerificationReconciliation::enabled()) {
            resolve(IdentityVerificationReconciliation::class)->fail($this->attemptId, $this->leaseToken, 'worker_failed');
        }
    }
}
