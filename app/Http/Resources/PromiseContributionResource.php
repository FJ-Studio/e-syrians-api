<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use App\Enums\Promises\ContributionKind;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Services\Promises\PromisePublicProjection;
use App\Services\Promises\PromiseResponsibilityLabels;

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
        $publishedPromise = $decision?->publishedPromiseRevision;
        $publishedUpdate = $decision?->publishedUpdateRevision;
        $payload = $this->detail ? ($revision?->getAttribute('payload') ?? []) : [];
        $kind = $this->resource->getAttribute('kind');
        $state = $this->resource->getAttribute('status');
        $locales = PromisePublicProjection::locales();
        $locale = $request->getPreferredLanguage($locales) ?? $locales[0];

        return [
            'id' => $this->uuid,
            'kind' => $kind->value,
            'state' => $state->value,
            'version' => $revision?->getAttribute('version'),
            'author' => $this->actor($this->submitter),
            'promise_id' => ($this->promise ?? $publishedPromise?->promise)?->getAttribute('uuid'),
            'update_id' => ($this->updateTarget ?? $publishedUpdate?->timelineUpdate)?->getAttribute('uuid'),
            'submitted_at' => $revision?->getAttribute('submitted_at')?->toISOString(),
            'updated_at' => $revision?->getAttribute('updated_at')?->toISOString(),
            ...($this->detail ? [
                'payload' => (object) $payload,
                ...($kind === ContributionKind::Promise ? [
                    'responsibility_labels' => PromiseResponsibilityLabels::resolve($payload['responsibles'] ?? [], $locale),
                ] : []),
                'editor' => $this->actor($revision?->editor),
                'review' => $decision === null ? null : [
                    'outcome' => $decision->getAttribute('outcome')->value,
                    'reason' => $decision->getAttribute('private_reason'),
                    'decided_at' => $decision->getAttribute('decided_at')->toISOString(),
                ],
                ...($decision?->directoryMap === null ? [] : [
                    'resolved_directory' => $decision->directoryMap->getAttribute('resolved_uuids'),
                ]),
                ...($kind === ContributionKind::TimelineUpdate ? [
                    'original_language' => $payload['original_language'] ?? null,
                    'body' => $payload['body'] ?? null,
                    'published_at' => $publishedUpdate?->getAttribute('published_at')?->toISOString(),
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
