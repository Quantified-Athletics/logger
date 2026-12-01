<?php

namespace App\Actions\Exercises;

use App\ExerciseLibrary\CategoryRegistry;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\RecordFields;
use App\ExerciseLibrary\RecordFieldText;
use App\Models\Exercise;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Saves the edit form for a gym's exercise. The form's fields make the gym's whole record: a field left
 * as the form showed it keeps its value, a changed field takes the submitted value, and a field whose
 * "Use the standard value" box is ticked takes the standard's. `GymExerciseRecordService` then stores
 * it as the gym's push would: on a standard id only what differs from the standard record, on a gym-only
 * id the whole record. The `aliases` field holds the gym's own spellings. The save moves the row's
 * `updated_at`, so the changes feed sends the new record to Prism. A save that changes the gym's record
 * writes one change row from `admin`, with the form's optional reason (#91). A retired exercise is
 * refused: only a new save from the gym brings it back (#97). The log type is never taken from the form
 * (#128 S4, M7b): it is kept as it was, and `clear_log_type_override` drops the gym's override.
 */
class UpdateGymExerciseAction
{
    public function __construct(
        private GymExerciseRecordService $records,
        private CategoryRegistry $categories,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  the input of `UpdateGymExerciseRequest`
     */
    public function execute(Exercise $exercise, array $validated, ?User $user): Exercise
    {
        if ($exercise->retired_at !== null) {
            throw ValidationException::withMessages([
                'retired' => 'The gym has removed this exercise, so it cannot be changed here. It comes back when the gym saves it again.',
            ]);
        }

        $standardRecord = $this->records->standardRecordsFor([$exercise->canonical_name])[$exercise->canonical_name] ?? null;
        $record = $this->wantedRecord($exercise, $validated, $standardRecord);

        return $this->records->save(
            $exercise->gym_id,
            $exercise->canonical_name,
            $record,
            $standardRecord,
            Carbon::now(),
            ExerciseLibraryChangeSource::Admin,
            $user,
            $validated['reason'] ?? null,
        );
    }

    /**
     * The gym's whole record as the form wants it.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>|null  $standardRecord
     * @return array<string, mixed>
     */
    private function wantedRecord(Exercise $exercise, array $validated, ?array $standardRecord): array
    {
        $gymRecord = $this->records->feedRecord($exercise) ?? [];
        $record = ['id' => $exercise->canonical_name];
        $refusals = [];

        foreach (RecordFields::SETTABLE as $field => $definition) {
            $input = $definition['column'] ?? 'aliases';
            $kind = $definition['kind'];

            if ($standardRecord !== null && ! empty($validated['use_standard_'.$input])) {
                continue;
            }

            $current = $kind === RecordFields::KIND_ALIASES
                ? ($gymRecord['aliases'] ?? [])
                : ($gymRecord[$field] ?? $standardRecord[$field] ?? null);

            if ($field === 'logType') {
                if (empty($validated['clear_log_type_override']) && $current !== null) {
                    $record[$field] = $current;
                }

                continue;
            }

            if (! array_key_exists($input, $validated) || RecordFieldText::unchanged($kind, $current, $validated[$input])) {
                $value = $current;
            } else {
                $value = RecordFieldText::parse($kind, $validated[$input]);
                if ($value !== null && ! $this->fits($field, $kind, $value)) {
                    $refusals[$input] = "{$input} holds ".json_encode($value).", not a {$kind}.";
                }
            }

            if ($value !== null) {
                $record[$field] = $value;
            }
        }

        if ($standardRecord === null && ! isset($record['name'])) {
            $refusals['name'] = 'A gym-only exercise needs a name.';
        }

        if ($refusals !== []) {
            throw ValidationException::withMessages($refusals);
        }

        return $record;
    }

    private function fits(string $field, string $kind, mixed $value): bool
    {
        return match (true) {
            $field === 'category' => is_string($value) && $this->categories->contains($value),
            $kind === RecordFields::KIND_INTEGER => is_int($value),
            $kind === RecordFields::KIND_BOOLEAN => is_bool($value),
            $kind === RecordFields::KIND_TIMESTAMP => is_string($value) && strtotime($value) !== false,
            $kind === RecordFields::KIND_MAP => is_array($value) && ($value === [] || ! array_is_list($value)),
            default => true,
        };
    }
}
