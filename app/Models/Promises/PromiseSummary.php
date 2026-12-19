<?php

declare(strict_types=1);

namespace App\Models\Promises;

use App\Enums\Promises\SummaryLocale;
use App\Enums\Promises\SummaryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromiseSummary extends Model
{
    protected $guarded = ['id'];

    protected $visible = ['language', 'status', 'generated_at', 'invalidated_at'];

    protected $attributes = ['status' => SummaryStatus::Pending->value];

    protected function casts(): array
    {
        return [
            'language' => SummaryLocale::class,
            'status' => SummaryStatus::class,
            'generated_at' => 'immutable_datetime',
            'invalidated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PromisePublicVersion, $this> */
    public function publicVersion(): BelongsTo
    {
        return $this->belongsTo(PromisePublicVersion::class, 'public_version_id');
    }
}
