<?php

namespace App\Http\Requests;

use App\ExerciseLibrary\RecordFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The edit form's save of a standard exercise: every record field as plain text under its column
 * (`aliases` for the aliases), Logger's own description and feed flag, and a required reason. Who may
 * save is `ExercisePolicy::update`; whether the values fit the record is `ExerciseLibraryOpsService`.
 * The form shows the log type read-only (#128 S4): a `log_type` still sent is accepted and ignored, and
 * `clear_log_type_override` clears an override the exercise holds.
 */
class UpdateStandardExerciseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'reason' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'log_type' => ['nullable', 'string'],
            'clear_log_type_override' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string'],
            'show_in_feed' => ['nullable', 'boolean'],
        ];

        foreach (RecordFields::SETTABLE as $definition) {
            $rules[$definition['column'] ?? 'aliases'] ??= ['nullable', 'string'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Give a reason for this change to the standard library.',
        ];
    }
}
