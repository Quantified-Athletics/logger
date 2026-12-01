<?php

namespace App\Actions\Exercises;

use App\ExerciseLibrary\EquipmentChoices;
use App\ExerciseLibrary\ExerciseFactsWriter;
use App\Models\Exercise;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Updates an athlete's own exercise from the web form. An equipment choice swaps the implements in its
 * equipment and keeps the rest (`EquipmentChoices`, #128 S3); without one its facts are left as they are.
 * A `log_type` the request still sends is ignored. An override the exercise holds is left alone unless
 * `clear_log_type_override` is ticked (#128 S4), which clears it so the facts decide the log type.
 */
class UpdateExerciseAction
{
    public function __construct(
        private EquipmentChoices $equipmentChoices,
        private ExerciseFactsWriter $factsWriter,
    ) {}

    public function execute(Request $request, Exercise $exercise, User $user): Exercise
    {
        // Validate the request
        $validated = $this->validateRequest($request, $user);
        
        // Check for name conflicts (excluding current exercise)
        $this->validateExerciseNameForUpdate($exercise, $validated['name'], $user);

        $exercise->fill([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'show_in_feed' => $validated['show_in_feed'] ?? false,
        ]);
        if (! empty($validated['clear_log_type_override'])) {
            $exercise->log_type_override = null;
        }
        if (isset($validated['equipment_choice'])) {
            $this->factsWriter->write($exercise, [
                'equipment' => $this->equipmentChoices->equipmentWith($validated['equipment_choice'], $exercise->equipment),
            ]);
        }
        $exercise->save();

        return $exercise->fresh();
    }
    
    private function validateRequest(Request $request, User $user): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'equipment_choice' => ['sometimes', 'required', Rule::in($this->equipmentChoices->keys())],
            'show_in_feed' => 'nullable|boolean',
            'clear_log_type_override' => 'nullable|boolean',
        ];

        return $request->validate($rules, [], ['name' => 'title']);
    }
    
    private function validateExerciseNameForUpdate(Exercise $exercise, string $name, User $user): void
    {
        // For updates, we need to check based on the current exercise's global status
        // since we're no longer changing it via the form
        if ($exercise->isGlobal()) {
            // Check if another global exercise with same name exists
            if (Exercise::global()->where('name', $name)->where('id', '!=', $exercise->id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'name' => 'A global exercise with this name already exists.'
                ]);
            }
        } else {
            // Check if user has another exercise with same name OR global exercise exists
            $userId = $exercise->user_id; // Use the exercise's current user_id, not the editing user
            $conflicts = Exercise::where('name', $name)
                ->where('id', '!=', $exercise->id)
                ->standardOrOwnedBy($userId)
                ->exists();

            if ($conflicts) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'name' => 'An exercise with this name already exists.'
                ]);
            }
        }
    }
}