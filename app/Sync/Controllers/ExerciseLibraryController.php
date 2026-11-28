<?php

namespace App\Sync\Controllers;

use App\ExerciseLibrary\ExerciseLibraryPullService;
use App\Sync\Requests\PullExerciseLibraryRequest;
use Illuminate\Http\JsonResponse;

class ExerciseLibraryController
{
    public function __construct(private ExerciseLibraryPullService $pullService) {}

    /**
     * The standard library, in full or changed since a library version.
     *
     * GET /api/sync/library?since=<version>
     */
    public function index(PullExerciseLibraryRequest $request): JsonResponse
    {
        return response()->json($this->pullService->pull($request->sinceVersion()));
    }
}
