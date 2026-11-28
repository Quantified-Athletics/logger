<?php

namespace App\Sync\Controllers;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\ExerciseLibraryPullService;
use App\Sync\Requests\ApplyExerciseLibraryOpsRequest;
use App\Sync\Requests\PullExerciseLibraryRequest;
use Illuminate\Http\JsonResponse;

class ExerciseLibraryController
{
    public function __construct(
        private ExerciseLibraryPullService $pullService,
        private ExerciseLibraryOpsService $opsService,
    ) {}

    /**
     * The standard library, in full or changed since a library version.
     *
     * GET /api/sync/library?since=<version>
     */
    public function index(PullExerciseLibraryRequest $request): JsonResponse
    {
        return response()->json($this->pullService->pull($request->sinceVersion()));
    }

    /**
     * Apply an editor's ops to the standard library, all or nothing. `applied` counts the ops that
     * changed a record (added, updated or merged).
     *
     * POST /api/sync/library/ops
     */
    public function store(ApplyExerciseLibraryOpsRequest $request): JsonResponse
    {
        try {
            $report = $this->opsService->apply($request->opsDocument(), false, $request->changeSource(), $request->user());
        } catch (ExerciseLibraryOpsRefusedException $refused) {
            return response()->json(['refused' => $refused->indexedRefusals()], 422);
        }

        return response()->json([
            'version' => ExerciseLibraryChange::currentVersion(),
            'applied' => $report['added'] + $report['updated'] + $report['merged'],
        ]);
    }
}
