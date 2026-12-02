<?php

namespace App\Actions\Exercises;

use App\ExerciseLibrary\EquipmentChoices;
use App\ExerciseLibrary\ExerciseFactsWriter;
use App\Models\Exercise;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Creates an athlete's own exercise from the web form. Its equipment choice is written as facts
 * (`EquipmentChoices`, #128 S3); a `log_type` the request still sends is ignored, and the log type is
 * worked out from the facts when it is read (`ExerciseLogTypes`).
 */
class CreateExerciseAction
{
    public function __construct(
        private EquipmentChoices $equipmentChoices,
        private ExerciseFactsWriter $factsWriter,
    ) {}

    public function execute(Request $request, User $user): Exercise
    {
        // Validate the request
        $validated = $this->validateRequest($request, $user);
        
        // Check for name conflicts
        $this->validateExerciseName($validated['name'], $user);

        $exercise = new Exercise([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'user_id' => $user->id, // All new exercises are user exercises
            'show_in_feed' => $validated['show_in_feed'] ?? false,
        ]);
        $this->factsWriter->write($exercise, [
            'equipment' => $this->equipmentChoices->equipmentWith($validated['equipment_choice'], null),
        ]);

        $exercise->save();
        
        return $exercise;
    }
    
    private function validateRequest(Request $request, User $user): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'equipment_choice' => ['required', Rule::in($this->equipmentChoices->keys())],
            'show_in_feed' => 'nullable|boolean',
        ];

        return $request->validate($rules, [], ['name' => 'title']);
    }
    
    private function validateExerciseName(string $name, User $user): void
    {
        // All new exercises are user exercises, so check for conflicts with user's exercises and global exercises
        $userId = $user->id;
        $conflicts = Exercise::where('name', $name)
            ->standardOrOwnedBy($userId)
            ->exists();

        if ($conflicts) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'name' => 'An exercise with this name already exists.'
            ]);
        }
    }
}