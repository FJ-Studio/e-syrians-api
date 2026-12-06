<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\IdentityVerificationReconciliation;

class ReconcileIdentityVerifications extends Command
{
    protected $signature = 'identity:reconcile-verifications {--dry-run : Count due attempts without leasing, dispatching or provider calls}';

    protected $description = 'Queue bounded Didit decision checks and recover stalled webhook inbox entries';

    public function handle(IdentityVerificationReconciliation $reconciliation): int
    {
        if (! IdentityVerificationReconciliation::enabled()) {
            $this->info('Identity verification reconciliation is disabled. No work was performed.');

            return self::SUCCESS;
        }
        if (! $reconciliation->ready()) {
            $this->error('Identity verification reconciliation requires live provider configuration, a durable queue and shared cache.');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->line('Due attempts: '.$reconciliation->due()->count().'. Preview only.');

            return self::SUCCESS;
        }
        $result = $reconciliation->dispatchDue();
        $this->line('Queued: '.$result['queued'].'; dispatch failures: '.$result['failed']);

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
