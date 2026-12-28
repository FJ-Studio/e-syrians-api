<?php

declare(strict_types=1);

namespace App\Http\Requests\Promises;

use App\Enums\Promises\ReviewOutcome;
use Illuminate\Foundation\Http\FormRequest;
use App\Models\Promises\NamedDirectoryRecord;
use Illuminate\Validation\ValidationException;

final class DecideContributionRequest extends FormRequest
{
    public function outcome(): ReviewOutcome
    {
        return match ($this->route('decision')) {
            'approve' => ReviewOutcome::Approve,
            'reject' => ReviewOutcome::Reject,
            'request-changes' => ReviewOutcome::RequestChanges,
            default => abort(404),
        };
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    protected function prepareForValidation(): void
    {
        abort_if(strlen($this->getContent()) > 32 * 1024, 413);

        $allowed = ['expected_version', 'reason', 'recaptcha_token'];
        if ($this->outcome() === ReviewOutcome::Approve) {
            $allowed[] = 'directory_resolutions';
            $allowed[] = 'directory_names';
        }
        $input = $this->validationData();
        if ($this->allFiles() !== [] || array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['payload' => 'Unexpected fields are not allowed.']);
        }

        foreach (['directory_resolutions', 'directory_names'] as $field) {
            $entries = $input[$field] ?? [];
            if (! is_array($entries)) {
                continue;
            }
            if (count($entries) > 20) {
                throw ValidationException::withMessages([$field => 'At most 20 directory references are accepted.']);
            }
            foreach (array_keys($entries) as $ref) {
                if (! is_string($ref) || preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/', $ref) !== 1) {
                    throw ValidationException::withMessages([$field => 'Use proposal references as object keys.']);
                }
            }
        }
    }

    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'reason' => [$this->outcome() === ReviewOutcome::Approve ? 'nullable' : 'required', 'string', 'max:2000'],
            'recaptcha_token' => ['sometimes', 'string', 'max:4096'],
            'directory_resolutions' => ['sometimes', 'array'],
            'directory_resolutions.*' => ['nullable', 'uuid'],
            'directory_names' => ['sometimes', 'array'],
            'directory_names.*' => ['required', 'array:'.implode(',', NamedDirectoryRecord::NAME_LOCALES)],
            'directory_names.*.*' => ['bail', 'required', 'string', 'max:160', 'not_regex:/<(?:\/?[a-z]|[!?])[^>]*>/i'],
        ];
    }
}
