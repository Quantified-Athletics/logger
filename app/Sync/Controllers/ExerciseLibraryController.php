<?php

namespace App\Sync\Controllers;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\ExerciseLibraryPullService;
use App\Sync\Controllers\Concerns\ValidatesGym;
use App\Sync\Requests\ApplyExerciseLibraryOpsRequest;
use App\Sync\Requests\PullExerciseLibraryRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ExerciseLibraryController
{
    use ValidatesGym;

    public function __construct(
        private ExerciseLibraryPullService $pullService,
        private ExerciseLibraryOpsService $opsService,
    ) {}

    /**
     * The standard library, in full or changed since a library version, with a `gym` part holding that
     * gym's own records when `gym` is given (#94). Public: it needs no token. The ETag hashes `since`, the
     * history's mark (its latest change's id and time, so a restored database never matches an answer
     * cached before the restore), the client's mark and the gym, so a 304 is answered from one query; an
     * unknown gym is a 404. A client sends the `mark` it was given with its `since`; when it is not the
     * history's mark at that version, the answer is full.
     *
     * GET /api/sync/library?since=<version>&mark=<mark>&gym=<gym>
     */
    public function index(PullExerciseLibraryRequest $request): Response
    {
        $since = $request->sinceVersion();
        $mark = $request->sinceMark();
        $gymId = $request->gymId();
        $etag = hash('sha256', 'library:'.($since ?? 'none').':'.ExerciseLibraryChange::historyMark()
            .($mark === null ? '' : ':mark:'.$mark).($gymId === null ? '' : ':gym:'.$gymId));

        $notModified = response()->noContent()->setEtag($etag);
        if ($notModified->isNotModified($request)) {
            return $notModified;
        }

        if ($gymId !== null) {
            $this->findGymOrFail($gymId);
        }

        return response()->json($this->pullService->pull($since, $gymId, $mark))->setEtag($etag);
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
