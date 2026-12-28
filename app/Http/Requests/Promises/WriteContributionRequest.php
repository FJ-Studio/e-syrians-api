<?php

declare(strict_types=1);

namespace App\Http\Requests\Promises;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class WriteContributionRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    public function rules(): array
    {
        return [
            ...($this->versioned() ? ['expected_version' => ['required', 'integer', 'min:1', 'max:4294967295']] : []),
            'recaptcha_token' => ['sometimes', 'string', 'max:4096'],
        ];
    }

    /** @return array<string, mixed> */
    public function contentFields(): array
    {
        if ($this->allFiles() !== []) {
            throw ValidationException::withMessages(['payload' => 'File uploads are not supported.']);
        }

        $fields = $this->validationData();
        unset($fields['recaptcha_token']);
        if ($this->versioned()) {
            unset($fields['expected_version']);
        }

        return $fields;
    }

    public function expectedVersion(): int
    {
        return (int) $this->validated('expected_version');
    }

    protected function prepareForValidation(): void
    {
        abort_if(strlen($this->getContent()) > 512 * 1024, 413);
    }

    private function versioned(): bool
    {
        return $this->isMethod('PATCH') || $this->routeIs('promise-tracker.submit');
    }
}
