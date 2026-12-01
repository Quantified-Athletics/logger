<?php

namespace App\Sync\Controllers;

use App\ExerciseLibrary\ExerciseFactsWriter;
use App\Models\Exercise;
use App\Sync\Requests\StoreSyncExerciseRequest;
use App\Sync\Services\ExerciseResolverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class ExerciseController
{
    public function __construct(
        private ExerciseResolverService $exerciseResolver,
        private ExerciseFactsWriter $factsWriter,
    ) {}

    /**
     * Create a user-scoped exercise from the Athlete app. The client sends the exercise's name as
     * `title` (required); a `name`, when sent, wins over it. The athlete's exercise with that canonical
     * name, or else with that name (soft-deleted included), is restored, updated and answered; a rename
     * onto a name another of their exercises holds keeps the old name. A canonical name that a standard
     * exercise carries as a former id answers with that standard exercise and creates nothing.
     * The exercise's facts (`equipment`, `motion`, `kinds`) and a `log_type` are written as facts
     * (`ExerciseFactsWriter`, #128 S3): a log type no facts reach is dropped, and the rules decide (#132).
     *
     * POST /api/sync/exercises
     */
    public function store(StoreSyncExerciseRequest $request): JsonResponse
    {
        $user = $request->user();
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

            $existing->fill([
                'name' => $namesake && ! $namesake->is($existing) ? $existing->name : $name,
                'show_in_feed' => $request->input('show_in_feed', true),
            ]);
            $this->factsWriter->write($existing, $request->facts(), $request->logType());
            $existing->save();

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
        $exercise = new Exercise([
            'name' => $name,
            'canonical_name' => $canonicalName,
            'user_id' => $user->id,
            'show_in_feed' => $request->input('show_in_feed', true),
        ]);
        $this->factsWriter->write($exercise, $request->facts(), $request->logType());
        $exercise->save();

        return response()->json([
            'status' => 'ok',
            'exercise_id' => $exercise->id,
            'canonical_name' => $exercise->canonical_name,
        ], 201);
    }
}
