<?php

declare(strict_types=1);

namespace App\Models\Promises;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\PublicationEvent;
use App\Enums\Promises\PublicationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Durable handoff for the later summary worker. */
final class PromiseSummaryRefreshRequest extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'public_version_id';

    protected $fillable = ['public_version_id', 'requested_at'];

    protected function casts(): array
    {
        return ['requested_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<PromisePublicVersion, $this> */
    public function publicVersion(): BelongsTo
    {
        return $this->belongsTo(PromisePublicVersion::class, 'public_version_id');
    }

    /** @param Builder<self> $query */
    protected function scopeReady(Builder $query): void
    {
        $query->whereNull('cancelled_at')
            ->whereIn('public_version_id', PromisePublicVersion::query()->currentOnPublishedPromise()->select('id'));
    }

    /**
     * Available to the future worker for its final database write only. Generate
     * the result outside the transaction. A takedown or newer version can win
     * while work is in flight; the callback then must not run.
     *
     * @param Closure(PromisePublicVersion): void $persist
     */
    public function withCurrentPublication(Closure $persist): bool
    {
        $candidate = $this->publicVersion()->first();
        if ($candidate === null) {
            return false;
        }

        return DB::transaction(function () use ($candidate, $persist): bool {
            $promise = $candidate->promise()->lockForUpdate()->first();
            if ($promise === null || $promise->getAttribute('publication_status') !== PublicationStatus::Published) {
                return false;
            }
            $head = $promise->publicVersions()->latest('version')->lockForUpdate()->first();
            if ($head === null || ! $candidate->is($head) || $head->getAttribute('event') === PublicationEvent::PromiseUnpublished
                || self::query()->whereKey($head->getKey())->whereNull('cancelled_at')->lockForUpdate()->first() === null) {
                return false;
            }

            $persist($head);

            return true;
        }, attempts: 3);
    }
}
