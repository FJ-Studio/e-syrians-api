<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\ContributionEvent;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromiseContributionEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['contribution_revision_id', 'actor_id', 'event', 'recorded_at'];

    protected $hidden = ['id', 'contribution_revision_id', 'actor_id'];

    protected function casts(): array
    {
        return [
            'event' => ContributionEvent::class,
            'recorded_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PromiseContributionRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseContributionRevision::class, 'contribution_revision_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Contribution audit events are immutable.'));
    }
}
