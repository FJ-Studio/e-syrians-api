<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Models\User;
use App\Enums\Promises\AssessmentStatus;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\PublicationEvent;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PromiseFormalAssessment extends ApprovedPromiseRecord
{
    public $timestamps = false;

    protected $visible = ['status', 'rationale', 'assessed_at', 'evidence'];

    protected function casts(): array
    {
        return [
            'status' => AssessmentStatus::class,
            'assessed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PromiseRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseRevision::class, 'promise_revision_id');
    }

    /** @return BelongsTo<PromisePublicVersion, $this> */
    public function basePublicVersion(): BelongsTo
    {
        return $this->belongsTo(PromisePublicVersion::class, 'base_public_version_id');
    }

    /** @return BelongsTo<PromisePublicVersion, $this> */
    public function publicVersion(): BelongsTo
    {
        return $this->belongsTo(PromisePublicVersion::class, 'public_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessed_by');
    }

    /** @return HasMany<PromiseFormalAssessmentEvidence, $this> */
    public function evidence(): HasMany
    {
        return $this->hasMany(PromiseFormalAssessmentEvidence::class, 'formal_assessment_id')->oldest('position');
    }

    protected function reviewKinds(): array
    {
        return [ContributionKind::Assessment];
    }

    protected function mutableFields(): array
    {
        return [];
    }

    protected function assertReviewTarget(PromiseContribution $contribution): void
    {
        $publication = $this->publicVersion()->first();
        if ($publication === null || $publication->getAttribute('event') !== PublicationEvent::AssessmentPublished
            || $publication->getAttribute('promise_id') !== $contribution->getAttribute('promise_id')
            || ! $this->getAttribute('status') instanceof AssessmentStatus
            || $this->getAttribute('status') === AssessmentStatus::NotAssessed) {
            throw new LogicException('A formal assessment requires a verdict and publication for the reviewed promise.');
        }
    }
}
