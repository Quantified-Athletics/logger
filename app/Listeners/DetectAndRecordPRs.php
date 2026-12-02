<?php

namespace App\Listeners;

use App\Events\LiftLogCompleted;
use App\Services\PRRecalculationService;

/**
 * Rebuilds the athlete's PRs on the exercise each time one of their logs completes (#141, X5): a new log,
 * an edit, a backdated log and a sync upsert of the same slot all take the one path, so the athlete's PRs on
 * the exercise always follow its current log type. PRs that still hold keep their rows and ids (#111).
 */
class DetectAndRecordPRs
{
    public function __construct(protected PRRecalculationService $prRecalculationService) {}

    /**
     * A soft-deleted exercise still gives its family, as the batch rebuild and today's one-log check read it.
     */
    public function handle(LiftLogCompleted $event): void
    {
        $this->prRecalculationService->recalculateAllPRsForExercise(
            $event->liftLog->user_id,
            $event->liftLog->exercise_id,
            includeTrashedExercise: true,
        );
    }
}
