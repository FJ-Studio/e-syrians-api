<?php

declare(strict_types=1);

namespace App\Models\Promises;

use Closure;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\PublicationEvent;
use App\Enums\Promises\PublicationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Durable, version-keyed handoff from publication to the summary worker. */
final class PromiseSummaryRefreshRequest extends Model
{
    public const int DEBOUNCE_SECONDS = 120;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'public_version_id';

    protected $fillable = ['public_version_id', 'requested_at'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }

    /** @return BelongsTo<PromisePublicVersion, $this> */
    public function publicVersion(): BelongsTo
    {
        return $this->belongsTo(PromisePublicVersion::class, 'public_version_id');
    }

    /** @param Builder<self> $query */
    protected function scopeReady(Builder $query): void
    {
        $query->whereNull('cancelled_at')->whereNull('finished_at')
            ->whereIn('public_version_id', PromisePublicVersion::query()->currentOnPublishedPromise()->select('id'));
    }

    /** @param Builder<self> $query */
    protected function scopeDue(Builder $query, CarbonInterface $now): void
    {
        $query->ready()->where('requested_at', '<=', $now->avoidMutation()->subSeconds(self::DEBOUNCE_SECONDS))
            ->where(static fn (Builder $wait) => $wait->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->where(static fn (Builder $lease) => $lease->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', $now));
    }

    public function canClaim(CarbonInterface $now): bool
    {
        return $this->getAttribute('finished_at') === null
            && $this->getAttribute('requested_at')->addSeconds(self::DEBOUNCE_SECONDS) <= $now
            && ($this->getAttribute('next_attempt_at') === null || $this->getAttribute('next_attempt_at') <= $now)
            && ($this->getAttribute('lease_expires_at') === null || $this->getAttribute('lease_expires_at') <= $now);
    }

    public function holdsLease(string $token, CarbonInterface $now): bool
    {
        return $this->getAttribute('finished_at') === null && $this->getAttribute('lease_token') === $token
            && $this->getAttribute('lease_expires_at') > $now;
    }

    /**
     * Claim or persist against the current publication while holding the same
     * parent lock as editorial changes. Provider work runs outside this lock.
     *
     * @param Closure(PromisePublicVersion, self): void $persist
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
            if ($head === null || ! $candidate->is($head) || $head->getAttribute('event') === PublicationEvent::PromiseUnpublished) {
                return false;
            }
            $request = self::query()->whereKey($head->getKey())->whereNull('cancelled_at')->lockForUpdate()->first();
            if ($request === null) {
                return false;
            }

            $persist($head, $request);

            return true;
        }, attempts: 3);
    }
}
