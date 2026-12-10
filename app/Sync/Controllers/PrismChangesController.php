<?php

namespace App\Sync\Controllers;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\Sync\Controllers\Concerns\ValidatesGym;
use App\Sync\Services\PrismFeedBuilder;
use App\Sync\Services\PrismFeedStream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class PrismChangesController
{
    use ValidatesGym;

    public function __construct(private readonly PrismFeedBuilder $feedBuilder) {}

    /**
     * Return gym-scoped changes and cursor for Prism sync.
     *
     * GET /api/sync/prism/{gym}/changes?since=<cursor>
     */
    public function index(Request $request, string $gym): JsonResponse
    {
        $this->findGymOrFail($gym);

        $since = null;
        if ($request->filled('since')) {
            $request->validate([
                'since' => 'date',
            ]);
            $since = Carbon::parse($request->query('since'));
        }

        $feed = $this->feedBuilder->build($gym, $since, PrismFeedStream::cases());
        // The mark lets Prism tell a restored library at the same version from the one it holds.
        $library = ExerciseLibraryChange::state();

        return response()->json([
            'status' => 'ok',
            'cursor' => $feed['cursor'],
            ...$feed['sections'],
            'libraryVersion' => $library['version'],
            'libraryMark' => $library['mark'],
        ]);
    }
}
