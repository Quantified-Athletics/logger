<?php

namespace App\Sync\Requests;

use App\ExerciseLibrary\ExerciseLibraryEditors;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /api/sync/prism/{gym}/exercises/{exerciseId}/promote` (#104): only a library editor
 * (an Admin on `exercise_library.editors`) may send it, as with `library/ops`. The reason is required, trimmed and
 * non-empty; `into` is the id of the standard exercise to merge a gym-only exercise into.
 */
class PromotePrismGymExerciseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ExerciseLibraryEditors::includes($this->user());
    }

    /**
     * The JSON body exactly as sent. The global middleware turns a blank `into` into `null` in the
     * request's input, which would promote the exercise instead of refusing the target. A body that
     * isn't a JSON object validates as empty, and so is refused.
     *
     * @return array<mixed>
     */
    public function validationData(): array
    {
        $body = json_decode($this->getContent(), true);

        return is_array($body) ? $body : [];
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
