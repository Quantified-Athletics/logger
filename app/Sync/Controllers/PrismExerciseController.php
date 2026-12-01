<?php

namespace App\Sync\Controllers;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\Sync\Actions\PromotePrismGymExerciseAction;
use App\Sync\Actions\UpsertPrismExercisesAction;
use App\Sync\Controllers\Concerns\ValidatesGym;
use App\Sync\Requests\PromotePrismGymExerciseRequest;
use App\Sync\Requests\StorePrismExercisesRequest;
use Illuminate\Http\JsonResponse;

class PrismExerciseController
{
    use ValidatesGym;

    public function __construct(
        private readonly UpsertPrismExercisesAction $upsertExercisesAction,
        private readonly PromotePrismGymExerciseAction $promoteGymExerciseAction,
    ) {
    }

    /**
     * Store a gym's pushed exercise records as its rows of exercises, and soft-delete the removed ones.
     */
    public function store(StorePrismExercisesRequest $request, string $gym): JsonResponse
    {
        $this->findGymOrFail($gym);

        $upserts = $request->validated('upserts', []);
        $removals = $request->validated('removals', []);

        $updatedAt = $this->upsertExercisesAction->execute($gym, $upserts, $removals, $request->user());

        return response()->json([
            'status' => 'ok',
            'updated_at' => $updatedAt->toIso8601String(),
        ]);
    }

    /**
     * Promote a gym's exercise to the standard library, or merge it into a standard exercise (#104).
     * A refusal answers as `library/ops` does: 422 `{refused: [{index, reason}]}`.
     *
     * POST /api/sync/prism/{gym}/exercises/{exerciseId}/promote
     */
    public function promote(PromotePrismGymExerciseRequest $request, string $gym, string $exerciseId): JsonResponse
    {
        $this->findGymOrFail($gym);

        $gymRow = $this->promoteGymExerciseAction->gymRowOrNull($gym, $exerciseId);
        if ($gymRow === null) {
            abort(404, 'Exercise not found.');
        }

        try {
            $standard = $this->promoteGymExerciseAction->execute($gymRow, $request->reason(), $request->into(), $request->user());
        } catch (ExerciseLibraryOpsRefusedException $refused) {
            return response()->json(['refused' => $refused->indexedRefusals()], 422);
        }

        return response()->json([
            'version' => ExerciseLibraryChange::currentVersion(),
            'id' => $standard->canonical_name,
        ]);
    }
}
