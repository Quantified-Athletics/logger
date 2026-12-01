<?php

namespace App\Sync\Requests;

use App\ExerciseLibrary\ExerciseLibraryEditors;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /api/sync/prism/{gym}/exercises/{exerciseId}/promote` (#104): only a library editor
 * (`exercise_library.editors`) may send it, as with `library/ops`. The reason is required, trimmed and
 * non-empty; `into` is the id of the standard exercise to merge a gym-only exercise into.
 */
class PromotePrismGymExerciseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExerciseLibraryEditors::includes($this->user());
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string'],
            'into' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Give a reason for the change history.',
        ];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }

    public function into(): ?string
    {
        $into = $this->validated('into');

        return is_string($into) ? $into : null;
    }
}
