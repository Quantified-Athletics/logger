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
            'gym' => ['sometimes', 'nullable', 'string', 'max:255'],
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
            'gym.string' => 'gym must be a gym id.',
            'gym.max' => 'gym must be a gym id.',
        ];
    }

    public function sinceVersion(): ?int
    {
        $since = $this->validated('since');

        return $since === null ? null : (int) $since;
    }

    /**
     * The gym whose own exercise records to add to the pull, or null for the standard library alone.
     */
    public function gymId(): ?string
    {
        $gym = $this->validated('gym');

        return $gym === null ? null : (string) $gym;
    }
}
