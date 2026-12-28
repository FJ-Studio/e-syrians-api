<?php

declare(strict_types=1);

namespace App\Http\Requests\Promises;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class UnpublishPromiseContentRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    protected function prepareForValidation(): void
    {
        abort_if(strlen($this->getContent()) > 32 * 1024, 413);

        if ($this->allFiles() !== [] || array_diff(
            array_keys($this->validationData()),
            ['expected_public_version', 'reason', 'recaptcha_token'],
        ) !== []) {
            throw ValidationException::withMessages(['payload' => 'Unexpected fields are not allowed.']);
        }
    }

    public function rules(): array
    {
        return [
            'expected_public_version' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'reason' => ['required', 'string', 'max:2000'],
            'recaptcha_token' => ['sometimes', 'string', 'max:4096'],
        ];
    }
}
