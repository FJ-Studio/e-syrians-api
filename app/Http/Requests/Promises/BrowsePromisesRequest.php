<?php

declare(strict_types=1);

namespace App\Http\Requests\Promises;

use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Enums\Promises\DeadlineState;
use App\Enums\Promises\AssessmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use App\Services\Promises\PromiseDeadlinePeriod;

final class BrowsePromisesRequest extends FormRequest
{
    public function rules(): array
    {
        $page = ['sometimes', 'integer', 'min:1', 'max:10000'];
        $search = ['sometimes', 'required', 'string', 'max:120'];
        $paging = ['page' => $page, 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];

        $calendar = $this->routeIs('promise-tracker.public.calendar');

        return match (true) {
            $this->routeIs('promise-tracker.public.index', 'promise-tracker.public.calendar') => [
                ...$paging,
                'q' => $search,
                'official_id' => ['sometimes', 'uuid'],
                'institution_id' => ['sometimes', 'uuid'],
                'subject_id' => ['sometimes', 'uuid'],
                'area_id' => ['sometimes', 'uuid'],
                'assessment' => ['sometimes', Rule::enum(AssessmentStatus::class)],
                'deadline_state' => ['sometimes', Rule::enum(DeadlineState::class)],
                'from' => [$calendar ? 'required' : 'required_with:to', 'date_format:Y-m-d'],
                'to' => [$calendar ? 'required' : 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
                ...($calendar ? [] : ['sort' => ['sometimes', Rule::in(['newest', 'oldest'])]]),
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

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [static function (Validator $validator): void {
            $data = $validator->getData();
            if (isset($data['from'], $data['to']) && ! $validator->errors()->hasAny(['from', 'to'])
                && ! PromiseDeadlinePeriod::validWindow($data['from'], $data['to'])) {
                $validator->errors()->add('to', 'The deadline window must use supported dates and span at most '.PromiseDeadlinePeriod::MAX_WINDOW_DAYS.' days.');
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if (array_diff_key($this->validationData(), $this->rules()) !== []) {
            throw ValidationException::withMessages(['query' => 'Unsupported query parameters.']);
        }
    }
}
