<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Promoting a user's exercise to the standard library: a required reason for the change history. Who
 * may promote is `ExercisePolicy::promoteToGlobal`, checked before the reason.
 */
class PromoteExerciseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('promoteToGlobal', $this->route('exercise')) ?? false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Give a reason for adding this exercise to the standard library.',
        ];
    }
}
