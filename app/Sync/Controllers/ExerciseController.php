<?php

namespace App\Sync\Controllers;

use App\Models\Exercise;
use App\Sync\Services\ExerciseResolverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ExerciseController
{
    public function __construct(private ExerciseResolverService $exerciseResolver) {}

    /**
     * Create a user-scoped exercise from the Athlete app. The client sends the exercise's name as
     * `title` (required); a `name`, when sent, wins over it. The athlete's exercise with that canonical
     * name, or else with that name (soft-deleted included), is restored, updated and answered; a rename
     * onto a name another of their exercises holds keeps the old name. A canonical name that a standard
     * exercise carries as a former id answers with that standard exercise and creates nothing.
     *
     * POST /api/sync/exercises
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'name' => 'nullable|string|max:255',
            'canonical_name' => 'nullable|string|max:255',
            'log_type' => 'required|string|max:50',
            'show_in_feed' => 'nullable|boolean',
        ]);

        $user = $request->user();
        $logType = $request->input('log_type');
        $name = $request->filled('name') ? $request->input('name') : $request->input('title');
        $canonicalName = $request->input('canonical_name') ?: Str::snake(Str::lower($name));

        $existing = Exercise::withTrashed()
            ->where('user_id', $user->id)
            ->where('canonical_name', $canonicalName)
            ->first()
            ?? $this->exerciseResolver->findOwnExerciseByName($name, $user);

        if ($existing) {
            // If soft-deleted, restore it
            if ($existing->trashed()) {
                $existing->restore();
            }
            $namesake = $this->exerciseResolver->findOwnExerciseByName($name, $user);

            $existing->update([
                'name' => $namesake && ! $namesake->is($existing) ? $existing->name : $name,
                'log_type' => $logType,
                'show_in_feed' => $request->input('show_in_feed', true),
            ]);

            return response()->json([
                'status' => 'ok',
                'exercise_id' => $existing->id,
                'canonical_name' => $existing->canonical_name,
            ]);
        }

        $standard = $this->exerciseResolver->findStandardExerciseByFormerId($canonicalName);

        if ($standard) {
            return response()->json([
                'status' => 'ok',
                'exercise_id' => $standard->id,
                'canonical_name' => $standard->canonical_name,
            ]);
        }

        // Create new user-scoped exercise
        $exercise = Exercise::create([
            'name' => $name,
            'canonical_name' => $canonicalName,
            'user_id' => $user->id,
            'log_type' => $logType,
            'show_in_feed' => $request->input('show_in_feed', true),
        ]);

        return response()->json([
            'status' => 'ok',
            'exercise_id' => $exercise->id,
            'canonical_name' => $exercise->canonical_name,
        ], 201);
    }
}
