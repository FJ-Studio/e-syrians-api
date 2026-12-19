<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\ContributionStatus;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Promises\PromiseContribution */
final class PromiseContributionResource extends JsonResource
{
    public function __construct(mixed $resource, private readonly bool $detail = true)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $revision = $this->latestRevision;
        $decision = $this->detail ? $revision?->decision : null;
        $payload = $this->detail ? ($revision?->getAttribute('payload') ?? []) : [];
        $kind = $this->resource->getAttribute('kind');
        $state = $this->resource->getAttribute('status');

        return [
            'id' => $this->uuid,
            'kind' => $kind->value,
            'state' => $state->value,
            'version' => $revision?->getAttribute('version'),
            'author' => $this->actor($this->submitter),
            'promise_id' => $this->promise?->getAttribute('uuid'),
            'update_id' => $this->updateTarget?->getAttribute('uuid'),
            'submitted_at' => $revision?->getAttribute('submitted_at')?->toISOString(),
            'updated_at' => $revision?->getAttribute('updated_at')?->toISOString(),
            ...($this->detail ? [
                'payload' => (object) $payload,
                'editor' => $this->actor($revision?->editor),
                'review' => $decision === null ? null : [
                    'outcome' => $decision->getAttribute('outcome')->value,
                    'reason' => $decision->getAttribute('private_reason'),
                    'decided_at' => $decision->getAttribute('decided_at')->toISOString(),
                ],
                ...($kind === ContributionKind::TimelineUpdate ? [
                    'original_language' => $payload['original_language'] ?? null,
                    'body' => $payload['body'] ?? null,
                    ...($state !== ContributionStatus::Approved ? ['published_at' => null] : []),
                ] : []),
            ] : []),
        ];
    }

    /** @return array<string, mixed>|null */
    private function actor(?User $actor): ?array
    {
        if ($actor === null) {
            return null;
        }

        return ['id' => $actor->uuid, 'name' => $actor->name, 'surname' => $actor->surname];
    }
}
