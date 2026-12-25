<?php

declare(strict_types=1);

namespace App\Services\Promises;

use LogicException;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseOfficeTerm;
use App\Models\Promises\PromiseInstitution;
use App\Models\Promises\NamedDirectoryRecord;
use App\Models\Promises\ApprovedPromiseRecord;
use App\Models\Promises\PromiseReviewDecision;
use Illuminate\Validation\ValidationException;
use App\Models\Promises\PromiseReviewDirectoryMap;

final class PromiseDirectoryPublisher
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $choices
     * @param array<string, array<string, string>> $names
     * @return list<array<string, mixed>>
     */
    public function publishBundle(PromiseReviewDecision $review, array $payload, array $choices, ?PromiseReviewDecision $previous, array $names): array
    {
        $proposals = array_column($payload['directory_proposals'] ?? [], null, 'ref');
        $prior = array_column($previous?->revision?->getAttribute('payload')['directory_proposals'] ?? [], null, 'ref');
        $oldMap = $previous?->directoryMap?->getAttribute('resolved_uuids') ?? [];
        $this->checkChoiceKeys($choices, array_keys($proposals));
        $this->checkNameKeys($names, array_filter($proposals, static fn (array $entry): bool => $entry['type'] !== 'office_term'));

        $resolved = [];
        // An office term can appear before the people and institutions it refers to.
        foreach (['official', 'institution', 'office_term'] as $type) {
            foreach ($proposals as $ref => $proposal) {
                if ($proposal['type'] !== $type) {
                    continue;
                }
                $choice = $this->choice($ref, $proposal, $choices, $oldMap[$ref] ?? null, $prior[$ref] ?? null);
                if ($choice !== null && isset($names[$ref]) && ! isset($choices[$ref])) {
                    $this->invalid('directory_resolutions.'.$ref, 'Confirm the existing entry before editing its translations.');
                }
                $resolved[$ref] = $this->materialize($review, $proposal, $resolved, $choice, $ref, $names[$ref] ?? []);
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
     * @param array<string, array<string, string>> $names
     */
    public function publishStandalone(PromiseReviewDecision $review, array $payload, array $choices, ?PromiseReviewDecision $previous, array $names): void
    {
        $hasRole = $payload['type'] === 'official' && isset($payload['office_term']);
        $this->checkChoiceKeys($choices, $hasRole ? ['entry', 'office_term'] : ['entry']);
        $oldMap = $previous?->directoryMap?->getAttribute('resolved_uuids') ?? [];
        $prior = $previous?->revision?->getAttribute('payload');
        // An affiliation edit is not a rename or a different person. Resolve the
        // person independently, then resolve the role with that exact person.
        $entry = $this->withoutOfficeTerm($payload);
        $choice = $this->choice('entry', $entry, $choices, $oldMap['entry'] ?? null, $prior === null ? null : $this->withoutOfficeTerm($prior));
        if ($choice !== null && isset($names['entry']) && ! isset($choices['entry'])) {
            $this->invalid('directory_resolutions.entry', 'Confirm the existing entry before editing its translations.');
        }
        $this->checkNameKeys($names, $payload['type'] === 'office_term' ? [] : ['entry' => $payload]);
        $record = $this->materialize($review, $entry, [], $choice, 'entry', $names['entry'] ?? []);
        $resolved = ['entry' => $record];
        if ($hasRole) {
            $role = $this->institutionalRole($payload['office_term'], $record->getAttribute('uuid'));
            $oldRole = isset($prior['office_term'], $oldMap['entry'])
                ? $this->institutionalRole($prior['office_term'], $oldMap['entry']) : null;
            $roleChoice = $this->choice('office_term', $role, $choices, $oldMap['office_term'] ?? null, $oldRole);
            $resolved['office_term'] = $this->materialize($review, $role, [], $roleChoice, 'office_term', []);
        }
        $this->saveMap($review, $resolved);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withoutOfficeTerm(array $payload): array
    {
        unset($payload['office_term']);

        return $payload;
    }

    /**
     * @param array<string, mixed> $role
     * @return array<string, mixed>
     */
    private function institutionalRole(array $role, string $officialUuid): array
    {
        return ['type' => 'office_term', ...$role, 'official_id' => $officialUuid];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, ApprovedPromiseRecord> $resolved
     * @param array<string, string> $names
     */
    private function materialize(PromiseReviewDecision $review, array $input, array $resolved, ?string $uuid, string $ref, array $names): ApprovedPromiseRecord
    {
        $type = $input['type'];
        $field = 'directory_resolutions.'.$ref;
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
            if ($type !== 'office_term') {
                $attributes += [
                    'name_translations' => $this->completeNames($input['language'], [...($input['name_translations'] ?? []), ...$names], $ref),
                    'names_review_id' => $review->getKey(),
                ];
            }
            $record = $model::query()->create($attributes);
            if (! $record->exists) {
                throw new LogicException('The approved directory record was not saved.');
            }

            return $record;
        }

        $record = $this->lookup($type, $uuid, $field, forUpdate: $names !== []);
        if ($record instanceof NamedDirectoryRecord && $names !== []) {
            $translated = $this->completeNames($record->getAttribute('language'), [...$record->translations(), ...$names], $ref);
            if ($translated !== $record->translations()) {
                if ((string) $record->getAttribute('names_review_id') === (string) $review->getKey()) {
                    $this->invalid("directory_names.$ref", 'Confirm consistent names for the same directory entry.');
                }
                if (! $record->update(['name_translations' => $translated, 'names_review_id' => $review->getKey()])) {
                    throw new LogicException('The approved directory translations were not saved.');
                }
            }
        }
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

    private function lookup(string $type, string $uuid, string $field, bool $forUpdate = false): ApprovedPromiseRecord
    {
        $model = $this->model($type);
        $query = $model::query()->where('uuid', $uuid);
        $record = ($forUpdate ? $query->lockForUpdate() : $query->sharedLock())->first();
        if ($record === null) {
            $this->invalid($field, 'Choose an existing approved directory entry of the matching type.');
        }

        return $record;
    }

    /**
     * @param array<string, string> $translations
     * @return array<string, string>
     */
    private function completeNames(string $originalLanguage, array $translations, string $ref): array
    {
        $primary = strtolower(explode('-', $originalLanguage, 2)[0]);
        $approved = [];
        foreach (NamedDirectoryRecord::NAME_LOCALES as $locale) {
            if ($locale === $primary) {
                continue; // The preserved original supplies this locale, even with a regional tag.
            }
            $label = trim($translations[$locale] ?? '');
            if ($label === '') {
                $this->invalid("directory_names.$ref.$locale", 'Confirm a public name in this language before approving.');
            }
            $approved[$locale] = $label;
        }

        return $approved;
    }

    /**
     * @param array<string, array<string, string>> $names
     * @param array<string, array<string, mixed>> $proposals
     */
    private function checkNameKeys(array $names, array $proposals): void
    {
        foreach (array_diff_key($names, $proposals) as $ref => $_) {
            $this->invalid('directory_names.'.$ref, 'This reference does not propose an official or institution.');
        }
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

        $names = [];
        foreach ($records as $ref => $entry) {
            if ($entry instanceof NamedDirectoryRecord && $entry->getAttribute('names_review_id') === $review->getKey()) {
                $names[$ref] = $entry->translations();
            }
        }
        $record = PromiseReviewDirectoryMap::query()->create([
            'review_id' => $review->getKey(),
            'resolved_uuids' => array_map(fn (ApprovedPromiseRecord $record): string => $record->getAttribute('uuid'), $records),
            'approved_names' => $names === [] ? null : $names,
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
