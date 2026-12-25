<?php

declare(strict_types=1);

namespace App\Services\Promises;

use App\Models\Promises\PromiseSource;
use App\Models\Promises\PromiseRevision;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

final class PromiseAssessmentEvidence
{
    /**
     * @param list<string> $uuids
     * @return Collection<int, PromiseSource>
     */
    public function existing(PromiseRevision $revision, array $uuids): Collection
    {
        if ($uuids === []) {
            return new Collection();
        }

        $ids = array_map(strtolower(...), $uuids);
        $positions = array_flip($ids);
        $sources = $revision->sources()->whereIn('uuid', $ids)->sharedLock()->get();
        if ($sources->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'evidence_source_ids' => 'Choose sources from the promise revision being assessed.',
            ]);
        }

        return $sources->sortBy(fn (PromiseSource $source): int => $positions[strtolower($source->getAttribute('uuid'))])->values();
    }
}
