<?php

declare(strict_types=1);

namespace App\Services\Promises;

use LogicException;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseOfficeTerm;
use App\Models\Promises\PromiseInstitution;
use App\Models\Promises\ApprovedPromiseRecord;
use App\Models\Promises\PromiseReviewDecision;
use Illuminate\Validation\ValidationException;
use App\Models\Promises\PromiseReviewDirectoryMap;

final class PromiseDirectoryPublisher
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $choices
     * @return list<array<string, mixed>>
     */
    public function publishBundle(PromiseReviewDecision $review, array $payload, array $choices, ?PromiseReviewDecision $previous): array
    {
        $proposals = array_column($payload['directory_proposals'] ?? [], null, 'ref');
        $prior = array_column($previous?->revision?->getAttribute('payload')['directory_proposals'] ?? [], null, 'ref');
        $oldMap = $previous?->directoryMap?->getAttribute('resolved_uuids') ?? [];
        $this->checkChoiceKeys($choices, array_keys($proposals));

        $resolved = [];
        // An office term can appear before the people and institutions it refers to.
        foreach (['official', 'institution', 'office_term'] as $type) {
            foreach ($proposals as $ref => $proposal) {
                if ($proposal['type'] !== $type) {
                    continue;
                }
                $choice = $this->choice($ref, $proposal, $choices, $oldMap[$ref] ?? null, $prior[$ref] ?? null);
                $resolved[$ref] = $this->materialize($review, $proposal, $resolved, $choice, 'directory_resolutions.'.$ref);
            }
        }
        $this->saveMap($review, $resolved);

        $responsibilities = [];
        foreach ($payload['responsibles'] as $input) {
            $official = $this->reference($input, 'official', $resolved);
            $institution = $this->reference($input, 'institution', $resolved);
            $term = $this->reference($input, 'office_term', $resolved);
            if ($term instanceof PromiseOfficeTerm) {
                $term->load(['official', 'institution']);
                if (($official !== null && $official->getKey() !== $term->getAttribute('official_id'))
                    || ($institution !== null && $institution->getKey() !== $term->getAttribute('institution_id'))) {
                    $this->invalid('responsibles', 'The resolved office term must match the responsible official and institution.');
                }
                $official = $term->official;
                $institution = $term->institution;
            }

            $responsibilities[] = [
                'official_id' => $official?->getKey(),
                'institution_id' => $institution?->getKey(),
                'office_term_id' => $term?->getKey(),
                'attribution_snapshot' => array_filter([
                    'official_id' => $official?->getAttribute('uuid'),
                    'official_name' => $official?->getAttribute('name'),
                    'official_language' => $official?->getAttribute('language'),
                    'institution_id' => $institution?->getAttribute('uuid'),
                    'institution_name' => $institution?->getAttribute('name'),
                    'institution_language' => $institution?->getAttribute('language'),
                    'office_term_id' => $term?->getAttribute('uuid'),
                    'role' => $term?->getAttribute('role'),
                    'role_language' => $term?->getAttribute('language'),
                    'starts_on' => $term?->getAttribute('starts_on')?->toDateString(),
                    'ends_on' => $term?->getAttribute('ends_on')?->toDateString(),
                ], static fn (mixed $value): bool => $value !== null),
            ];
        }

        return $responsibilities;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $choices
     */
    public function publishStandalone(PromiseReviewDecision $review, array $payload, array $choices, ?PromiseReviewDecision $previous): void
    {
        $this->checkChoiceKeys($choices, ['entry']);
        $oldMap = $previous?->directoryMap?->getAttribute('resolved_uuids') ?? [];
        $choice = $this->choice('entry', $payload, $choices, $oldMap['entry'] ?? null, $previous?->revision?->getAttribute('payload'));
        $record = $this->materialize($review, $payload, [], $choice, 'directory_resolutions.entry');
        $this->saveMap($review, ['entry' => $record]);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, ApprovedPromiseRecord> $resolved
     */
    private function materialize(PromiseReviewDecision $review, array $input, array $resolved, ?string $uuid, string $field): ApprovedPromiseRecord
    {
        $type = $input['type'];
        $attributes = ['language' => $input['language'], 'approved_review_id' => $review->getKey()];
        if ($type === 'office_term') {
            $attributes += [
                'role' => $input['role'],
                'official_id' => $this->reference($input, 'official', $resolved)?->getKey(),
                'institution_id' => $this->reference($input, 'institution', $resolved)?->getKey(),
                'starts_on' => $input['starts_on'] ?? null,
                'ends_on' => $input['ends_on'] ?? null,
            ];
        } else {
            $attributes['name'] = $input['name'];
        }

        $model = $this->model($type);
        if ($uuid === null) {
            $record = $model::query()->create($attributes);
            if (! $record->exists) {
                throw new LogicException('The approved directory record was not saved.');
            }

            return $record;
        }

        $record = $this->lookup($type, $uuid, $field);
        if ($type === 'office_term' && ($record->getAttribute('official_id') !== $attributes['official_id']
            || $record->getAttribute('institution_id') !== $attributes['institution_id'])) {
            $this->invalid($field, 'Choose an office term for the resolved official and institution, or explicitly create a new term.');
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, ApprovedPromiseRecord> $resolved
     */
    private function reference(array $input, string $type, array $resolved): ?ApprovedPromiseRecord
    {
        if (isset($input[$type.'_proposal_ref'])) {
            return $resolved[$input[$type.'_proposal_ref']];
        }

        return isset($input[$type.'_id']) ? $this->lookup($type, $input[$type.'_id'], $type.'_id') : null;
    }

    private function lookup(string $type, string $uuid, string $field): ApprovedPromiseRecord
    {
        $model = $this->model($type);
        $record = $model::query()->where('uuid', $uuid)->sharedLock()->first();
        if ($record === null) {
            $this->invalid($field, 'Choose an existing approved directory entry of the matching type.');
        }

        return $record;
    }

    /** @return class-string<ApprovedPromiseRecord> */
    private function model(string $type): string
    {
        return match ($type) {
            'official' => PromiseOfficial::class,
            'institution' => PromiseInstitution::class,
            'office_term' => PromiseOfficeTerm::class,
            default => throw new LogicException('Unsupported promise directory record type.'),
        };
    }

    /**
     * @param array<string, mixed> $proposal
     * @param array<string, string|null> $choices
     * @param array<string, mixed>|null $prior
     */
    private function choice(string $ref, array $proposal, array $choices, ?string $formerUuid, ?array $prior): ?string
    {
        if (array_key_exists($ref, $choices)) {
            return $choices[$ref];
        }

        // Key ordering in JSON does not indicate that the author changed the proposal.
        if ($formerUuid !== null && $proposal != $prior) {
            $this->invalid('directory_resolutions.'.$ref, 'This proposal changed. Choose an existing entry, or explicitly create a new one with null.');
        }

        return $formerUuid;
    }

    /**
     * @param array<string, string|null> $choices
     * @param list<string> $refs
     */
    private function checkChoiceKeys(array $choices, array $refs): void
    {
        foreach (array_diff(array_keys($choices), $refs) as $ref) {
            $this->invalid('directory_resolutions.'.$ref, 'This reference is not in the reviewed revision.');
        }
    }

    /** @param array<string, ApprovedPromiseRecord> $records */
    private function saveMap(PromiseReviewDecision $review, array $records): void
    {
        if ($records === []) {
            return;
        }

        $record = PromiseReviewDirectoryMap::query()->create([
            'review_id' => $review->getKey(),
            'resolved_uuids' => array_map(fn (ApprovedPromiseRecord $record): string => $record->getAttribute('uuid'), $records),
        ]);
        if (! $record->exists) {
            throw new LogicException('The approved directory resolutions were not saved.');
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
