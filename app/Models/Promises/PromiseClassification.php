<?php

declare(strict_types=1);

namespace App\Models\Promises;

use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\ClassificationKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class PromiseClassification extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'pivot'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function casts(): array
    {
        return [
            'kind' => ClassificationKind::class,
            'labels' => 'array',
        ];
    }

    /** @return BelongsToMany<PromiseRevision, $this> */
    public function revisions(): BelongsToMany
    {
        return $this->belongsToMany(PromiseRevision::class, 'promise_revision_classification');
    }
}
