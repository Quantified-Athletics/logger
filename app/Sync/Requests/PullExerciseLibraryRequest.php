<?php

namespace App\Sync\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PullExerciseLibraryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'since' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'since.integer' => 'since must be a library version.',
            'since.min' => 'since must be a library version.',
        ];
    }

    public function sinceVersion(): ?int
    {
        $since = $this->validated('since');

        return $since === null ? null : (int) $since;
    }
}
