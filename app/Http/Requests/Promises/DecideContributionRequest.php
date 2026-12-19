<?php

declare(strict_types=1);

namespace App\Http\Requests\Promises;

use App\Enums\Promises\ReviewOutcome;
use Illuminate\Foundation\Http\FormRequest;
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
        }
        $input = $this->validationData();
        if ($this->allFiles() !== [] || array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['payload' => 'Unexpected fields are not allowed.']);
        }

        $resolutions = $input['directory_resolutions'] ?? [];
        if (is_array($resolutions)) {
            if (count($resolutions) > 20) {
                throw ValidationException::withMessages(['directory_resolutions' => 'At most 20 resolution choices are accepted.']);
            }
            foreach (array_keys($resolutions) as $ref) {
                if (! is_string($ref) || preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/', $ref) !== 1) {
                    throw ValidationException::withMessages(['directory_resolutions' => 'Use proposal references as object keys.']);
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
        ];
    }
}
