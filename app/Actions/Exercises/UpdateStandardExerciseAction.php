<?php

namespace App\Actions\Exercises;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\RecordFields;
use App\ExerciseLibrary\RecordFieldText;
use App\Models\Exercise;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Saves the edit form for a standard exercise. The record fields the form changed become one `update`
 * op (a blank field removes it) run through `ExerciseLibraryOpsService` as source `admin`, so the save
 * lands in the change history. A refused op saves nothing. Logger's own description and feed flag are
 * saved as the user-exercise form saves them, after the op.
 */
class UpdateStandardExerciseAction
{
    public function __construct(
        private ExerciseLibraryOpsService $opsService,
        private ExerciseLibraryExportService $exportService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  the input of `UpdateStandardExerciseRequest`
     */
    public function execute(Exercise $exercise, array $validated, User $user): Exercise
    {
        $this->refuseNameTakenByAnotherStandardExercise($exercise, $validated['name']);

        $set = $this->changedFields($exercise, $validated);

        if ($set !== []) {
            try {
                $this->opsService->apply(
                    ['ops' => [['op' => 'update', 'id' => $exercise->canonical_name, 'set' => $set, 'reason' => $validated['reason']]]],
                    false,
                    ExerciseLibraryChangeSource::Admin,
                    $user,
                );
            } catch (ExerciseLibraryOpsRefusedException $exception) {
                throw ValidationException::withMessages(['library' => $exception->refusals]);
            }
        }

        $exercise->refresh()->update([
            'description' => $validated['description'] ?? null,
            'show_in_feed' => $validated['show_in_feed'] ?? false,
        ]);

        return $exercise->fresh();
    }

    /**
     * The record fields whose submitted value differs from the record's, under their record names.
     * A field the form didn't send stays as it is. `log_type` is compared against the resolved log type
     * the form showed, not the override (#88), so an untouched save adds no override.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function changedFields(Exercise $exercise, array $validated): array
    {
        $record = $this->exportService->resolvedRecord($exercise);
        $set = [];

        foreach (RecordFields::SETTABLE as $field => $definition) {
            $input = $definition['column'] ?? 'aliases';
            if (! array_key_exists($input, $validated)
                || RecordFieldText::unchanged($definition['kind'], $record[$field], $validated[$input])) {
                continue;
            }

            $wanted = RecordFieldText::parse($definition['kind'], $validated[$input]);
            if (! RecordFieldText::same($definition['kind'], $record[$field], $wanted)) {
                $set[$field] = $wanted;
            }
        }

        return $set;
    }

    private function refuseNameTakenByAnotherStandardExercise(Exercise $exercise, string $name): void
    {
        if (Exercise::global()->where('name', $name)->where('id', '!=', $exercise->id)->exists()) {
            throw ValidationException::withMessages([
                'name' => 'A global exercise with this name already exists.',
            ]);
        }
    }
}
