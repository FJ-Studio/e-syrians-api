<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PromiseFormalAssessmentEvidence extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'promise_formal_assessment_evidence';

    protected $guarded = ['id'];

    protected $visible = ['uuid', 'url', 'publisher', 'language', 'excerpt', 'video_offset_seconds', 'published_on', 'captured_at'];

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
        ];
    }

    /** @return BelongsTo<PromiseFormalAssessment, $this> */
    public function assessment(): BelongsTo
    {
        return $this->belongsTo(PromiseFormalAssessment::class, 'formal_assessment_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Published assessment evidence is immutable.'));
    }
}
