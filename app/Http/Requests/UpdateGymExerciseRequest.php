<?php

namespace App\Http\Requests;

use App\ExerciseLibrary\RecordFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The edit form's save of a gym's exercise: every record field as plain text under its column
 * (`aliases` for the gym's own spellings), a `use_standard_<column>` box per field the gym set, and an
 * optional reason for the change's history. The form shows the log type read-only (#128 S4), and a
 * `log_type` sent is refused: the record carries no log type (Cue 3.0, #132). The category isn't on the
 * form (#154): a `category` sent is ignored, and the save keeps the category the record holds.
 * Who may save is `ExercisePolicy::update`; whether a value fits its field is `UpdateGymExerciseAction`.
 */
class UpdateGymExerciseRequest extends FormRequest
{
    /**
     * Record fields the form leaves out: a save keeps their stored value.
     */
    private const FIELDS_NOT_ON_THE_FORM = ['category'];

    /**
     * The record fields the form shows and saves, as `RecordFields::SETTABLE` holds them.
     *
     * @return array<string, array{column: string|null, kind: string}>
     */
    public static function formFields(): array
    {
        return array_diff_key(RecordFields::SETTABLE, array_flip(self::FIELDS_NOT_ON_THE_FORM));
    }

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

        foreach (self::formFields() as $definition) {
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
