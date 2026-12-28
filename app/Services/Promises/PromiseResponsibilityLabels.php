<?php

declare(strict_types=1);

namespace App\Services\Promises;

use Illuminate\Support\Str;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseOfficeTerm;
use App\Models\Promises\PromiseInstitution;
use App\Models\Promises\NamedDirectoryRecord;

final class PromiseResponsibilityLabels
{
    /**
     * Display-only metadata for the exact saved references, never part of the editable payload.
     *
     * @param list<array<string, string|null>> $references
     * @return list<array{reference: array<string, string|null>, label: string|null}>
     */
    public static function resolve(array $references, string $locale): array
    {
        if ($references === []) {
            return [];
        }

        // Batch the referenced UUIDs; do not scan the directory or query once per responsibility.
        $officials = PromiseOfficial::query()->humanApproved()
            ->whereIn('uuid', self::ids($references, 'official_id'))->get()->keyBy('uuid');
        $institutions = PromiseInstitution::query()->humanApproved()
            ->whereIn('uuid', self::ids($references, 'institution_id'))->get()->keyBy('uuid');
        $terms = PromiseOfficeTerm::query()->humanApproved()
            ->whereIn('uuid', self::ids($references, 'office_term_id'))
            ->whereIn('official_id', PromiseOfficial::query()->humanApproved()->select('id'))
            ->whereIn('institution_id', PromiseInstitution::query()->humanApproved()->select('id'))
            ->with('official:'.NamedDirectoryRecord::PUBLIC_COLUMNS, 'institution:'.NamedDirectoryRecord::PUBLIC_COLUMNS)
            ->get()->keyBy('uuid');

        return array_map(static function (array $reference) use ($officials, $institutions, $terms, $locale): array {
            $label = null;
            // Unpublished proposals have no approved directory name to resolve yet.
            $proposed = array_filter($reference, static fn ($value, $key): bool => $value !== null && str_ends_with($key, '_proposal_ref'), ARRAY_FILTER_USE_BOTH);
            if ($proposed === []) {
                $termId = $reference['office_term_id'] ?? null;
                if ($termId !== null) {
                    $term = $terms->get(strtolower($termId));
                    if ($term !== null) {
                        if ((isset($reference['official_id']) && strcasecmp($reference['official_id'], $term->official->uuid) !== 0)
                            || (isset($reference['institution_id']) && strcasecmp($reference['institution_id'], $term->institution->uuid) !== 0)) {
                            return ['reference' => $reference, 'label' => null];
                        }
                        $label = implode(' · ', [
                            PromisePublicProjection::directory($term->official, $locale)['name'],
                            $term->getAttribute('role'),
                            PromisePublicProjection::directory($term->institution, $locale)['name'],
                        ]);
                    }
                } else {
                    $names = [];
                    foreach (['official_id' => $officials, 'institution_id' => $institutions] as $field => $entries) {
                        if (! isset($reference[$field])) {
                            continue;
                        }
                        $entry = $entries->get(strtolower($reference[$field]));
                        if ($entry === null) {
                            return ['reference' => $reference, 'label' => null];
                        }
                        $names[] = PromisePublicProjection::directory($entry, $locale)['name'];
                    }
                    $label = $names === [] ? null : implode(' · ', $names);
                }
            }

            return ['reference' => $reference, 'label' => $label];
        }, $references);
    }

    /**
     * @param list<array<string, string|null>> $references
     * @return list<string>
     */
    private static function ids(array $references, string $field): array
    {
        $ids = [];
        foreach ($references as $reference) {
            $value = $reference[$field] ?? null;
            if (is_string($value) && Str::isUuid($value)) {
                $ids[] = strtolower($value);
            }
        }

        return array_values(array_unique($ids));
    }
}
