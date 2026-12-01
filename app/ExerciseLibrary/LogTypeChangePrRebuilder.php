<?php

namespace App\ExerciseLibrary;

use App\Services\PRRecalculationService;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds an exercise's PRs, for every athlete with logs on it, when a save changes its `log_type`
 * (#96): its PRs follow its log type, so a change of type rebuilds them instead of being refused.
 *
 * The rebuild runs once the save's transaction commits, or at once outside one. A transaction that saves
 * many exercises (a library ops document, `exercise-library:resolve-log-types`, a Prism push) collects
 * their ids and rebuilds them in one batch when it commits; a rolled-back transaction rebuilds nothing.
 * Registered as a scoped singleton so one request or command shares the pending ids.
 */
class LogTypeChangePrRebuilder
{
    /**
     * @var array<int, int>
     */
    private array $pending = [];

    public function logTypeChanged(int $exerciseId): void
    {
        $alreadyScheduled = $this->pending !== [];
        $this->pending[$exerciseId] = $exerciseId;

        if ($alreadyScheduled) {
            return;
        }

        DB::afterRollBack(function (): void {
            $this->pending = [];
        });
        DB::afterCommit(fn () => $this->rebuildPending());
    }

    private function rebuildPending(): void
    {
        $exerciseIds = array_values($this->pending);
        $this->pending = [];

        if ($exerciseIds === []) {
            return;
        }

        app(PRRecalculationService::class)->recalculateAllPRsBatch(null, $exerciseIds);
    }
}
