<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use Illuminate\Database\Eloquent\Model;

final class PromiseReviewDirectoryMap extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'review_id';

    protected $fillable = ['review_id', 'resolved_uuids', 'approved_names'];

    protected $hidden = ['review_id', 'resolved_uuids', 'approved_names'];

    protected function casts(): array
    {
        return ['resolved_uuids' => 'array', 'approved_names' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Reviewed directory resolutions are immutable.'));
    }
}
