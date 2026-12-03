<?php

namespace App\Services\PR;

use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use App\Services\PRRecalculationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps every athlete's PRs on the family its exercise's computed log type gives (#141, X1), for
 * `prs:follow-exercises`. An exercise's log type is worked out from its record, and from the standard row
 * under a gym row, so an edit to either, or a new copy of the log type rules, can move its PRs to another
 * family; this rebuilds them afterwards, through the batch rebuild.
 *
 * - When the rules file's fingerprint differs from the one it last ran under, or it has none, it rebuilds
 *   every PR.
 * - Otherwise it rebuilds the exercises updated since its last run, soft-deleted ones included, and the
 *   live gym rows on the `canonical_name` of any standard row among them.
 *
 * The rebuild keeps PRs that still hold, with their ids, and writes only rows that differ, so a rebuild
 * over current PRs writes nothing. The fingerprint and the last run are kept in the cache, and stored
 * only once a run has finished, so a failed run is retried whole.
 */
class ExerciseChangePrFollower
{
    public const FINGERPRINT_KEY = 'prs:follow-exercises:rules-fingerprint';

    public const LAST_RUN_KEY = 'prs:follow-exercises:last-run';

    private const NAME_CHUNK = 500;

    public function __construct(private PRRecalculationService $prRecalculation) {}

    /**
     * Rebuild what changed since the last run.
     *
     * @return array{rebuilt: 'all'|'changed', exercises: int} what was rebuilt; `exercises` counts the
     *                                                         changed ones and is 0 for a full rebuild.
     */
    public function follow(): array
    {
        $fingerprint = LogTypeRules::fingerprint();
        $startedAt = Carbon::now()->startOfSecond();
        $lastRun = Cache::get(self::LAST_RUN_KEY);

        if (Cache::get(self::FINGERPRINT_KEY) !== $fingerprint || ! is_string($lastRun)) {
            $this->prRecalculation->recalculateAllPRsBatch();
            $result = ['rebuilt' => 'all', 'exercises' => 0];
        } else {
            $exerciseIds = $this->exercisesChangedSince(Carbon::parse($lastRun));
            if ($exerciseIds !== []) {
                $this->prRecalculation->recalculateAllPRsBatch(exerciseIds: $exerciseIds);
            }
            $result = ['rebuilt' => 'changed', 'exercises' => count($exerciseIds)];
        }

        Cache::forever(self::FINGERPRINT_KEY, $fingerprint);
        Cache::forever(self::LAST_RUN_KEY, $startedAt->toDateTimeString());

        return $result;
    }

    /**
     * The exercises updated at or after the cutoff, soft-deleted ones included, and the live gym rows on
     * any standard row among them. The cutoff is the second the last run started, since `updated_at`
     * keeps whole seconds: an edit in that second is rebuilt again, never missed.
     *
     * @return array<int, int>
     */
    private function exercisesChangedSince(Carbon $cutoff): array
    {
        $changed = Exercise::withTrashed()
            ->where('updated_at', '>=', $cutoff)
            ->toBase()
            ->get(['id', 'user_id', 'gym_id', 'canonical_name']);

        $exerciseIds = $changed->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $standardNames = $changed
            ->filter(fn (object $row): bool => $row->user_id === null && $row->gym_id === null && $row->canonical_name !== null)
            ->pluck('canonical_name')
            ->unique()
            ->values()
            ->all();

        foreach (array_chunk($standardNames, self::NAME_CHUNK) as $names) {
            $gymRowIds = Exercise::query()
                ->whereNotNull('gym_id')
                ->whereIn('canonical_name', $names)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $exerciseIds = [...$exerciseIds, ...$gymRowIds];
        }

        return array_values(array_unique($exerciseIds));
    }
}
