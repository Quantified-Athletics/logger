<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The merge page's post for a gym-only exercise (#102): the standard exercise to merge it into and a
 * required reason for the change history. Who may merge is `ExercisePolicy::merge`, checked before this;
 * whether the target takes it is `MergeGymExerciseIntoStandardAction`.
 */
class MergeGymExerciseRequest extends FormRequest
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
            'target_exercise_id' => ['required', 'integer', 'exists:exercises,id'],
            'reason' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Give a reason for merging this gym exercise into a standard exercise.',
        ];
    }
}
