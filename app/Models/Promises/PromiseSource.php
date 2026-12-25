<?php

declare(strict_types=1);

namespace App\Models\Promises;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromiseSource extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'promise_revision_id'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function casts(): array
    {
        return [
            'published_on' => 'immutable_date',
            'captured_at' => 'immutable_datetime',
            'video_offset_seconds' => 'integer',
            'is_deadline_evidence' => 'boolean',
        ];
    }

    /** @return BelongsTo<PromiseRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseRevision::class, 'promise_revision_id');
    }
}
