<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use App\Enums\Promises\DeadlineType;
use Illuminate\Database\Migrations\Migration;
use App\Services\Promises\PromiseDeadlinePeriod;

return new class () extends Migration {
    public function up(): void
    {
        DB::table('promise_revisions')->select('id', 'deadline_type', 'deadline_details')
            ->whereNull('deadline_start_on')->whereNull('deadline_end_on')->whereNotNull('deadline_details')
            ->where('deadline_type', '!=', DeadlineType::None->value)->chunkById(250, static function ($rows): void {
                foreach ($rows as $row) {
                    $type = DeadlineType::tryFrom($row->deadline_type);
                    $details = json_decode($row->deadline_details, true, flags: JSON_THROW_ON_ERROR);
                    $period = $type === null ? null : PromiseDeadlinePeriod::fromRecorded($type, $details['value'] ?? null);
                    if ($period !== null) {
                        DB::table('promise_revisions')->where('id', $row->id)
                            ->whereNull('deadline_start_on')->whereNull('deadline_end_on')->update($period->columns());
                    }
                }
            });
    }

    public function down(): void
    {
        // Leave valid derived data in the existing nullable columns. Earlier
        // code ignores them, and newly written bounds must not be cleared.
    }
};
