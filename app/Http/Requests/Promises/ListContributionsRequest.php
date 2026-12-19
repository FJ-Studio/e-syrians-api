<?php

declare(strict_types=1);

namespace App\Http\Requests\Promises;

use Illuminate\Validation\Rule;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\ContributionStatus;
use Illuminate\Foundation\Http\FormRequest;

final class ListContributionsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'kind' => ['sometimes', Rule::enum(ContributionKind::class)],
            'state' => ['sometimes', Rule::enum(ContributionStatus::class)],
        ];
    }
}
