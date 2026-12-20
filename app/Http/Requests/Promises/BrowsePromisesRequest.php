<?php

declare(strict_types=1);

namespace App\Http\Requests\Promises;

use Illuminate\Validation\Rule;
use App\Enums\Promises\AssessmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class BrowsePromisesRequest extends FormRequest
{
    public function rules(): array
    {
        $page = ['sometimes', 'integer', 'min:1', 'max:10000'];
        $search = ['sometimes', 'required', 'string', 'max:120'];
        $paging = ['page' => $page, 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];

        return match (true) {
            $this->routeIs('promise-tracker.public.index') => [
                ...$paging,
                'q' => $search,
                'official_id' => ['sometimes', 'uuid'],
                'institution_id' => ['sometimes', 'uuid'],
                'subject_id' => ['sometimes', 'uuid'],
                'area_id' => ['sometimes', 'uuid'],
                'assessment' => ['sometimes', Rule::enum(AssessmentStatus::class)],
                'deadline_state' => ['sometimes', Rule::in(['dated', 'undated'])],
                'sort' => ['sometimes', Rule::in(['newest', 'oldest'])],
            ],
            $this->routeIs('promise-tracker.public.officials.index', 'promise-tracker.public.institutions.index') => [
                ...$paging, 'q' => $search,
            ],
            $this->routeIs('promise-tracker.public.options') => [
                'subject_page' => $page,
                'area_page' => $page,
                'per_page' => $paging['per_page'],
            ],
            $this->routeIs('promise-tracker.public.show') => [],
            default => $paging,
        };
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->query->all();
    }

    public function perPage(): int
    {
        return (int) $this->validated('per_page', 25);
    }

    public function page(string $parameter = 'page'): int
    {
        return (int) $this->validated($parameter, 1);
    }

    protected function prepareForValidation(): void
    {
        if (array_diff_key($this->validationData(), $this->rules()) !== []) {
            throw ValidationException::withMessages(['query' => 'Unsupported query parameters.']);
        }
    }
}
