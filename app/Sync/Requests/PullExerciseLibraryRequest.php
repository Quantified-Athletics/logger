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
            'mark' => ['sometimes', 'nullable', 'string', 'max:64'],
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
     * The mark the client was sent with its `since` version, or null from a client that keeps none.
     */
    public function sinceMark(): ?string
    {
        $mark = $this->validated('mark');

        return $mark === null ? null : (string) $mark;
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
