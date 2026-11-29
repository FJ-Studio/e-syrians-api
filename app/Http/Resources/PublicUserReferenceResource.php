<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Public content references only: never used for authenticated account/session responses. */
class PublicUserReferenceResource extends JsonResource
{
    public function __construct(mixed $resource, private readonly bool $compact = false)
    {
        // Laravel filters a nested JsonResource with a null resource to null
        // before serialization. An empty array keeps this public placeholder.
        parent::__construct($resource ?? []);
    }

    public function toArray(Request $request): array
    {
        if ($this->resource instanceof User && ! $this->resource->trashed()) {
            $data = (new UserResource($this->resource))->resolve($request);
            $data['is_deleted'] = false;
        } else {
            $locale = $request->getPreferredLanguage(array_keys(config('e-syrians.locales', [])))
                ?? config('app.fallback_locale', 'en');
            $data = [
                'uuid' => null,
                'name' => __('api.deleted_user', [], $locale),
                'surname' => '',
                'avatar' => null,
                'created_at' => null,
                'hometown' => null,
                'country' => null,
                'birth_year' => null,
                'gender' => null,
                'ethnicity' => null,
                'community_verified_at' => null,
                'verified_at' => null,
                'verification_badge' => null,
                'is_deleted' => true,
            ];
        }

        if ($this->compact) {
            // Preserve the existing option-author shape, including a null
            // avatar. The full account resource normally strips null fields.
            return [
                'uuid' => $data['uuid'],
                'name' => $data['name'],
                'surname' => $data['surname'] ?? '',
                'avatar' => $data['avatar'] ?? null,
                'is_deleted' => $data['is_deleted'],
            ];
        }

        return $data;
    }
}
