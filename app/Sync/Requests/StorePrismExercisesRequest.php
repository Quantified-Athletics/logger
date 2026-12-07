<?php

namespace App\Sync\Requests;

use App\ExerciseLibrary\GymRecordDiff;
use App\ExerciseLibrary\RecordFields;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StorePrismExercisesRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request. A record's keys are record fields, `id` or
     * `clears`; any other key refuses the whole batch, naming the key. A `logType` is refused with why: the
     * record carries no log type (Cue 3.0, #132). `clears` (#160, Cue Y2a) is a list of record field names
     * a gym may clear: one that names `id`, `name`, `aliases`, `formerIds` or no record field refuses the
     * batch. A retired limit field in it is dropped, as it is as a key. A limit outside its field's range,
     * or a `suggestable` that is no boolean, refuses the batch too.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'upserts' => ['present', 'array'],
            'upserts.*.exercise_id' => ['required', 'string', 'max:255'],
            'upserts.*.record' => ['required', 'array', $this->onlyRecordFields(...)],
            'removals' => ['present', 'array'],
            'removals.*.exercise_id' => ['required', 'string', 'max:255'],
            'device_id' => ['nullable', 'string', 'max:36'],
        ];
    }

    private function onlyRecordFields(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        if (array_key_exists('logType', $value)) {
            $fail("{$attribute}: ".RecordFields::LOG_TYPE_REFUSAL);

            return;
        }

        $unknownKeys = GymRecordDiff::unknownKeys($value);
        if ($unknownKeys !== []) {
            $fail("{$attribute} has keys that are not exercise record fields: ".implode(', ', $unknownKeys).'.');

            return;
        }

        $this->refuseUnfitLimits($attribute, $value, $fail);

        if (array_key_exists(RecordFields::CLEARS, $value)) {
            $this->refuseUnclearable($attribute, $value[RecordFields::CLEARS], $fail);
        }
    }

    /**
     * The limit columns are small unsigned integers and a boolean, so a value outside its field's range or
     * of another type refuses the batch here instead of failing the write on MySQL (#160).
     *
     * @param  array<string, mixed>  $record
     */
    private function refuseUnfitLimits(string $attribute, array $record, Closure $fail): void
    {
        foreach (RecordFields::SETTABLE as $field => $definition) {
            $value = $record[$field] ?? null;
            if ($value === null) {
                continue;
            }

            if (isset($definition['max']) && ! (is_int($value) && RecordFields::inRange($definition, $value))) {
                $fail("{$attribute}.{$field} must be a whole number from {$definition['min']} to {$definition['max']}.");
            } elseif ($field === 'suggestable' && ! is_bool($value)) {
                $fail("{$attribute}.{$field} must be true or false.");
            }
        }
    }

    private function refuseUnclearable(string $attribute, mixed $clears, Closure $fail): void
    {
        if (! is_array($clears) || ! array_is_list($clears) || array_filter($clears, fn (mixed $field): bool => ! is_string($field)) !== []) {
            $fail("{$attribute}.clears must be a list of record field names.");

            return;
        }

        $refused = array_values(array_unique(array_filter(
            $clears,
            fn (string $field): bool => ! RecordFields::isClearable($field) && ! in_array($field, RecordFields::RETIRED_FIELDS, true),
        )));

        if ($refused !== []) {
            $fail("{$attribute}.clears names fields a gym cannot clear: ".implode(', ', $refused).'.');
        }
    }
}
