<?php

namespace App\Http\Requests;

use App\ExerciseLibrary\RecordFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The edit form's save of a gym's exercise: every record field as plain text under its column
 * (`aliases` for the gym's own spellings), a `use_standard_<column>` box per field the gym set, and an
 * optional reason for the change's history. The form shows the log type read-only (#128 S4), and a
 * `log_type` sent is refused: the record carries no log type (Cue 3.0, #132).
 * Who may save is `ExercisePolicy::update`; whether a value fits its field is `UpdateGymExerciseAction`.
 */
class UpdateGymExerciseRequest extends FormRequest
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
        $rules = [];

        foreach (RecordFields::SETTABLE as $definition) {
            $input = $definition['column'] ?? 'aliases';
            $rules[$input] = ['nullable', 'string'];
            $rules['use_standard_'.$input] = ['nullable', 'boolean'];
        }

        $rules['name'][] = 'max:255';
        $rules['reason'] = ['nullable', 'string'];
        $rules['log_type'] = ['prohibited'];

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'log_type.prohibited' => 'The log type is not set here: the rules derive the log type from the equipment, motion and kinds.',
        ];
    }
}
