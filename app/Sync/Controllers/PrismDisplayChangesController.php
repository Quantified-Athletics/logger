<?php

namespace App\Sync\Controllers;

use App\Sync\Controllers\Concerns\ValidatesGym;
use App\Sync\Models\PrismProgramDestination;
use App\Sync\Services\PrismFeedBuilder;
use App\Sync\Services\PrismFeedStream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

class PrismDisplayChangesController
{
    use ValidatesGym;

    /** The keys a display's destination row carries; everything else on the `/changes` row stays out. */
    private const DESTINATION_KEYS = [
        'program_uuid',
        'type',
        'momence_track',
        'momence_cycle_prefix',
        'momence_bridge_prefix',
        'momence_bridge_weeks',
        'deleted_at',
        'updated_at',
    ];

    public function __construct(private readonly PrismFeedBuilder $feedBuilder) {}

    /**
     * A gym's programs, cells and Momence destinations for a gym display, without sign-in.
     *
     * GET /api/sync/prism/{gym}/display/changes?since=<cursor>
     */
    public function index(Request $request, string $gym): JsonResponse
    {
        $gymModel = $this->findGymOrFail($gym);

        $since = null;
        if ($request->filled('since')) {
            $request->validate([
                'since' => 'date',
            ]);
            $since = Carbon::parse($request->query('since'));
        }

        $feed = $this->feedBuilder->build($gym, $since, [
            PrismFeedStream::Programs,
            PrismFeedStream::Cells,
            PrismFeedStream::Destinations,
        ]);

        return response()->json([
            'status' => 'ok',
            'cursor' => $feed['cursor'],
            'gym' => [
                'id' => $gymModel->id,
                'timezone' => $gymModel->timezone,
            ],
            'programs' => $feed['sections']['programs'],
            'cells' => $feed['sections']['cells'],
            'destinations' => $this->momenceDestinations($feed['sections']['destinations']),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $destinations
     * @return list<array<string, mixed>>
     */
    private function momenceDestinations(array $destinations): array
    {
        return collect($destinations)
            ->filter(fn (array $row): bool => $row['type'] === PrismProgramDestination::TYPE_MOMENCE)
            ->map(fn (array $row): array => Arr::only($row, self::DESTINATION_KEYS))
            ->values()
            ->all();
    }
}
