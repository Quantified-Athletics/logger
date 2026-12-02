<?php

namespace App\Services;

use App\ExerciseLibrary\ExerciseLogTypes;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\PersonalRecord;
use App\Services\PR\PrEngine;
use App\Services\PR\PrReconciler;
use Illuminate\Support\Facades\DB;

class PRRecalculationService
{
    public function __construct(
        protected PRDetectionService $prDetectionService,
        protected PrEngine $prEngine,
        protected PrReconciler $prReconciler = new PrReconciler(),
    ) {}
    
    /**
     * Recalculate ALL PRs for an exercise
     * This is called when a lift is updated, backdated, or deleted
     *
     * The rebuilt PRs are reconciled against the stored rows (#111): a PR that still holds keeps its row
     * and id, so its high-fives, comments and read marks stay attached; a PR no longer computed is
     * soft-deleted, never hard-deleted.
     *
     * @param int $userId User ID
     * @param int $exerciseId Exercise ID
     * @param bool $includeTrashedExercise Take the family from a soft-deleted exercise too, as
     *                                     computedRowsForExercise does. Without it such an exercise has
     *                                     no family here, and every PR on it is soft-deleted.
     * @return void
     */
    public function recalculateAllPRsForExercise(int $userId, int $exerciseId, bool $includeTrashedExercise = false): void
    {
        DB::transaction(function () use ($userId, $exerciseId, $includeTrashedExercise) {
            $logs = $this->logsForExercise($userId, $exerciseId);

            if ($logs->isEmpty()) {
                // No logs → no PRs; the reconcile soft-deletes any orphans.
                $this->reconcileStoredPrs($userId, $exerciseId, [], []);
                return;
            }

            // SINGLE-PASS rebuild: resolve the family once, walk the logs chronologically accumulating
            // history IN MEMORY, shape PRs from metrics we already have, then reconcile them against
            // the stored rows. The per-save detectPRsWithDetails path is untouched.
            $exercise = $includeTrashedExercise
                ? $logs->first()->exercise()->withTrashed()->first()
                : $logs->first()->exercise;
            $family = $exercise
                ? $this->prEngine->resolveFamilyForLogType($exercise->log_type)
                : null;

            if (!$family) {
                // Family unresolvable / no PRs (e.g. banded) — nothing to build.
                LiftLog::whereIn('id', $logs->pluck('id'))->update(['is_pr' => false, 'pr_count' => 0]);
                $this->reconcileStoredPrs($userId, $exerciseId, [], []);
                return;
            }

            // Build all PR rows for this exercise's logs in memory (chronological pass, no DB).
            [$rows, $chainKeys, $prCounts] = $this->buildRowsForLogs($logs, $family);

            // Flag updates in TWO queries regardless of log count: reset all, then one CASE update
            // for the logs that scored ≥1 PR.
            LiftLog::whereIn('id', $logs->pluck('id'))->update(['is_pr' => false, 'pr_count' => 0]);
            $this->applyPrCountFlags(array_filter($prCounts, fn ($c) => $c > 0));

            $this->reconcileStoredPrs($userId, $exerciseId, $rows, $chainKeys);
        });
    }

    /**
     * The PR rows the rebuild computes for one athlete on one exercise, in memory and without writing
     * anything: the same logs, metrics, history and shaping recalculateAllPRsForExercise uses. The slot
     * backfill (#119) matches stored rows against these. A soft-deleted exercise still gives its family, as
     * on the save path and in the batch rebuild.
     *
     * @return array<int, array<string, mixed>>
     */
    public function computedRowsForExercise(int $userId, int $exerciseId): array
    {
        $logs = $this->logsForExercise($userId, $exerciseId);
        $exercise = $logs->first()?->exercise()->withTrashed()->first();
        $family = $exercise ? $this->prEngine->resolveFamilyForLogType($exercise->log_type) : null;

        if (!$family) {
            return [];
        }

        return $this->buildRowsForLogs($logs, $family)[0];
    }

    /**
     * Every log of one athlete on one exercise, oldest first (id breaks a tie), with its exercise and sets.
     */
    private function logsForExercise(int $userId, int $exerciseId): \Illuminate\Database\Eloquent\Collection
    {
        return LiftLog::where('user_id', $userId)
            ->where('exercise_id', $exerciseId)
            ->with(['exercise', 'liftSets'])
            ->orderBy('logged_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * Write one athlete's rebuilt PRs for one exercise through PrReconciler (#111): kept rows are
     * updated in place, trashed matches restored, unmatched computed rows inserted and unmatched live
     * rows soft-deleted. Writes nothing when nothing changed. The caller holds the transaction.
     *
     * @param array<int, array<string, mixed>> $rows The computed rows, in chronological build order.
     * @param array<int, string> $chainKeys Parallel to $rows: the supersession chain of each row.
     */
    private function reconcileStoredPrs(int $userId, int $exerciseId, array $rows, array $chainKeys): void
    {
        $stored = PersonalRecord::withTrashed()
            ->where('user_id', $userId)
            ->where('exercise_id', $exerciseId)
            ->orderBy('id')
            ->toBase()
            ->get([
                'id', 'user_id', 'exercise_id', 'lift_log_id', 'pr_type', 'rep_count', 'weight', 'pr_slot', 'unit',
                'value', 'previous_pr_id', 'previous_value', 'achieved_at', 'deleted_at',
            ])
            ->map(fn ($row): array => (array) $row)
            ->all();

        $plan = $this->prReconciler->reconcile($stored, array_values($rows), array_values($chainKeys));

        if (!$plan->changesAnything()) {
            return;
        }

        if ($plan->softDeletes !== []) {
            PersonalRecord::query()->whereKey($plan->softDeletes)->delete();
        }

        if ($plan->restores !== []) {
            PersonalRecord::onlyTrashed()->whereKey($plan->restores)->restore();
        }

        foreach ($plan->updates as $id => $changes) {
            PersonalRecord::query()->whereKey($id)->update($changes);
        }

        $insertedIds = [];
        foreach ($plan->inserts as $index => $row) {
            $insertedIds[$index] = (int) PersonalRecord::query()->insertGetId($row);
        }

        foreach ($plan->previousIdWrites($insertedIds) as $id => $previousId) {
            PersonalRecord::query()->whereKey($id)->update(['previous_pr_id' => $previousId]);
        }
    }

    /**
     * Batch recalc for the historical/migration path (prs:calculate-historical and data migrations).
     * Reads plain rows with the query builder, computes in memory, and reconciles each athlete's PRs on
     * each exercise against the stored rows in its own transaction (#111), as the live path does: a PR
     * that still holds keeps its row and id, a PR no longer computed is soft-deleted, nothing is
     * hard-deleted, and new rows take the ids the database gives them.
     *
     * @param int[]|null $userIds     Restrict to these users (null = all).
     * @param int[]|null $exerciseIds Restrict to these exercises (null = all).
     * @param callable|null $onProgress Optional (int $doneCombos, int $totalCombos) tick for CLI progress.
     */
    public function recalculateAllPRsBatch(?array $userIds = null, ?array $exerciseIds = null, ?callable $onProgress = null): void
    {
        // NO ELOQUENT HYDRATION on the hot path. Hydrating LiftLog/LiftSet models (attribute casting,
        // mutators, relations, magic __get) dominated the CPU. Instead we read plain rows with the
        // query builder and compute over native arrays. The engine (computeMetrics/detectPRs/Reductions)
        // reads set fields via array access (extractValue's is_array branch), so it consumes native rows.

        // STREAM BY USER-BATCH so peak memory stays flat regardless of user count. PR chains never
        // cross users, so a user is a clean processing boundary.

        // Resolve the target user id list once (small — one int per user). Union of users that have
        // logs and users that have live PR rows (the latter catches orphan pairs to soft-delete).
        $userQuery = DB::table('lift_logs')->whereNull('deleted_at')->distinct();
        if ($userIds !== null) {
            $userQuery->whereIn('user_id', $userIds);
        }
        if ($exerciseIds !== null) {
            $userQuery->whereIn('exercise_id', $exerciseIds);
        }
        $targetUserIds = $userQuery->pluck('user_id');

        $prUserQuery = PersonalRecord::query()->toBase()->distinct();
        if ($userIds !== null) {
            $prUserQuery->whereIn('user_id', $userIds);
        }
        if ($exerciseIds !== null) {
            $prUserQuery->whereIn('exercise_id', $exerciseIds);
        }
        $targetUserIds = $targetUserIds->merge($prUserQuery->pluck('user_id'))->unique()->values()->all();

        if (empty($targetUserIds)) {
            return;
        }

        $now = now();
        $done = 0;
        $total = count($targetUserIds);

        // Process ~USER_BATCH users at a time. Memory is bounded by one batch's logs+sets.
        foreach (array_chunk($targetUserIds, self::USER_BATCH) as $userBatch) {
            $this->recalcUserBatch($userBatch, $exerciseIds, $now);
            $done += count($userBatch);
            if ($onProgress) {
                $onProgress(min($done, $total), $total);
            }
        }
    }

    /**
     * Rebuild PRs for one batch of users. Loads only these users' logs+sets, computes, sets the log
     * flags, then reconciles each (user, exercise) pair in its own transaction. Pairs that only have
     * live PR rows left (every log deleted) reconcile against nothing, which soft-deletes them.
     *
     * @param int[]    $userBatch
     * @param int[]|null $exerciseIds
     */
    private function recalcUserBatch(array $userBatch, ?array $exerciseIds, \Illuminate\Support\Carbon $now): void
    {
        // Logs for these users on exercises that still have a row (a soft-deleted one included), ordered
        // so a linear scan yields chronological logs per (user, exercise).
        $logQuery = DB::table('lift_logs')
            ->join('exercises', 'exercises.id', '=', 'lift_logs.exercise_id')
            ->whereNull('lift_logs.deleted_at')
            ->whereIn('lift_logs.user_id', $userBatch)
            ->orderBy('lift_logs.user_id')
            ->orderBy('lift_logs.exercise_id')
            ->orderBy('lift_logs.logged_at')
            ->orderBy('lift_logs.id')
            ->select([
                'lift_logs.id', 'lift_logs.user_id', 'lift_logs.exercise_id', 'lift_logs.logged_at',
                'lift_logs.is_pr', 'lift_logs.pr_count',
            ]);
        if ($exerciseIds !== null) {
            $logQuery->whereIn('lift_logs.exercise_id', $exerciseIds);
        }
        $logRows = $logQuery->get()->all();
        $logTypes = $this->logTypesOf($logRows);

        // This batch's sets, grouped by lift_log_id.
        $logIds = array_map(fn ($l) => $l->id, $logRows);
        $setsByLog = [];
        foreach (array_chunk($logIds, self::CHUNK) as $chunk) {
            foreach (DB::table('lift_sets')
                ->whereNull('deleted_at')
                ->whereIn('lift_log_id', $chunk)
                ->orderBy('id')
                ->get(['lift_log_id', 'weight', 'unit', 'reps', 'time', 'distance', 'distance_unit', 'calories', 'band_color']) as $s) {
                $setsByLog[$s->lift_log_id][] = (array) $s;
            }
        }

        // (user|exercise) => [userId, exerciseId, rows, chainKeys]. Seeded with every pair that has
        // live PR rows, so a pair whose logs are all gone still reconciles (to nothing).
        $pairs = [];
        $prPairQuery = PersonalRecord::query()->toBase()
            ->whereIn('user_id', $userBatch)
            ->distinct()
            ->select(['user_id', 'exercise_id']);
        if ($exerciseIds !== null) {
            $prPairQuery->whereIn('exercise_id', $exerciseIds);
        }
        foreach ($prPairQuery->get() as $pair) {
            $pairs[$pair->user_id.'|'.$pair->exercise_id] = [(int) $pair->user_id, (int) $pair->exercise_id, [], []];
        }

        $prCounts = [];       // logId => count (only >0)

        $i = 0;
        $n = count($logRows);
        while ($i < $n) {
            $first = $logRows[$i];
            $userId = $first->user_id;
            $exerciseId = $first->exercise_id;
            $family = $this->prEngine->resolveFamilyForLogType($logTypes[$exerciseId] ?? null);

            $group = [];
            while ($i < $n && $logRows[$i]->user_id === $userId && $logRows[$i]->exercise_id === $exerciseId) {
                $group[] = $logRows[$i];
                $i++;
            }

            if (!$family) {
                $pairs[$userId.'|'.$exerciseId] = [(int) $userId, (int) $exerciseId, [], []];
                continue;
            }

            [$rows, $chainKeys, $counts] = $this->buildRowsForNativeLogs($group, $setsByLog, $family, $now);
            $pairs[$userId.'|'.$exerciseId] = [(int) $userId, (int) $exerciseId, $rows, $chainKeys];

            foreach ($counts as $logId => $c) {
                if ($c > 0) {
                    $prCounts[$logId] = $c;
                }
            }
        }

        // Flags: write only the logs whose flags differ from the computed ones, so a rebuild that changes
        // nothing writes nothing (#141): clear the ones that no longer score, then set the scorers' counts.
        $toClear = [];
        $toSet = [];
        foreach ($logRows as $log) {
            $count = $prCounts[$log->id] ?? 0;
            if ((bool) $log->is_pr === $count > 0 && (int) $log->pr_count === $count) {
                continue;
            }
            if ($count === 0) {
                $toClear[] = $log->id;
            } else {
                $toSet[$log->id] = $count;
            }
        }
        foreach (array_chunk($toClear, self::CHUNK) as $chunk) {
            DB::table('lift_logs')->whereIn('id', $chunk)->update(['is_pr' => false, 'pr_count' => 0]);
        }
        foreach (array_chunk($toSet, self::CHUNK, true) as $chunk) {
            $this->applyPrCountFlags($chunk);
        }

        foreach ($pairs as [$userId, $exerciseId, $rows, $chainKeys]) {
            DB::transaction(fn () => $this->reconcileStoredPrs($userId, $exerciseId, $rows, $chainKeys));
        }
    }

    /**
     * The computed log type of each exercise the log rows are on, soft-deleted ones included, keyed by
     * exercise id (#141): one query for the exercises and, through `ExerciseLogTypes::forMany`, one for
     * the standard rows under any gym rows among them.
     *
     * @param  array<int, object{exercise_id: int}>  $logRows
     * @return array<int, string>
     */
    private function logTypesOf(array $logRows): array
    {
        $exerciseIds = array_values(array_unique(array_map(fn ($l) => (int) $l->exercise_id, $logRows)));
        if ($exerciseIds === []) {
            return [];
        }

        $exercises = [];
        foreach (array_chunk($exerciseIds, self::CHUNK) as $chunk) {
            foreach (Exercise::withTrashed()->whereIn('id', $chunk)->get() as $exercise) {
                $exercises[] = $exercise;
            }
        }

        return app(ExerciseLogTypes::class)->forMany($exercises);
    }

    /**
     * Native-row variant of buildRowsForLogs: consumes plain log rows (stdClass with id/user_id/
     * exercise_id/logged_at) + a lift_log_id => set-arrays map, with ZERO Eloquent. Feeds the engine
     * native arrays (['lift_sets' => [...]]) — computeMetrics/extractValue read array access directly.
     * Byte-identical output to buildRowsForLogs; the only difference is the input type (native vs model).
     *
     * @return array{0: array<int,array<string,mixed>>, 1: array<int,string>, 2: array<int,int>}
     */
    private function buildRowsForNativeLogs(array $logRows, array $setsByLog, string $family, \Illuminate\Support\Carbon $now): array
    {
        $history = [];
        $rows = [];
        $chainKeys = [];
        $prCounts = [];

        foreach ($logRows as $log) {
            $sets = $setsByLog[$log->id] ?? [];
            $metrics = $this->prEngine->computeMetrics(['lift_sets' => $sets], $family);
            $detected = $this->prEngine->detectPRs($metrics, $history, $family);

            $logUnit = $sets[0]['unit'] ?? 'lbs';
            $prs = $this->prDetectionService->shapeDetailedPRs($detected['prs'], $logUnit, count($sets));

            foreach ($prs as $pr) {
                $rows[] = [
                    'user_id' => $log->user_id,
                    'exercise_id' => $log->exercise_id,
                    'lift_log_id' => $log->id,
                    'pr_type' => $pr['type'],
                    'rep_count' => $pr['rep_count'] ?? null,
                    'weight' => $pr['weight'] ?? null,
                    'pr_slot' => $pr['slot'],
                    'unit' => $pr['unit'] ?? $logUnit,
                    'value' => $pr['value'],
                    'previous_pr_id' => null,
                    'previous_value' => $pr['previous_value'] ?? null,
                    'achieved_at' => $log->logged_at,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $chainKeys[] = $this->chainKeyForPr($pr);
            }

            $prCounts[$log->id] = count($prs);
            $this->prDetectionService->foldMetricsIntoHistory($history, $metrics, $family);
        }

        return [$rows, $chainKeys, $prCounts];
    }

    /**
     * Chunk size for bulk insert / CASE updates — small enough to stay under MySQL's default
     * max_allowed_packet and cap memory + lock duration, large enough to keep the query count tiny.
     */
    private const CHUNK = 500;

    /**
     * Users processed per streamed batch in recalculateAllPRsBatch. Bounds peak memory to one batch's
     * logs+sets (≈ USER_BATCH × ~100 logs × ~4 sets) rather than the whole dataset, so the batch recalc
     * stays flat-memory from 12 users to 800+.
     */
    private const USER_BATCH = 50;

    /**
     * Build the PR rows for ONE exercise's chronologically-ordered logs, in memory, with zero DB
     * access. Returns [rows, chainKeys, prCounts] where rows[] are insert-ready arrays (previous_pr_id
     * null — linked after insert), chainKeys[] is parallel to rows[] (the supersession chain each row
     * belongs to), and prCounts is logId => PR count. Shared by the per-pair and batch recalc paths so
     * both produce byte-identical rows.
     *
     * @return array{0: array<int,array<string,mixed>>, 1: array<int,string>, 2: array<int,int>}
     */
    private function buildRowsForLogs(\Illuminate\Support\Collection|\Illuminate\Database\Eloquent\Collection $logs, string $family, ?\Illuminate\Support\Carbon $now = null): array
    {
        $now ??= now();

        $history = [];
        $rows = [];
        $chainKeys = [];
        $prCounts = [];

        foreach ($logs as $log) {
            $metrics = $this->prEngine->computeMetrics($log, $family);
            $detected = $this->prEngine->detectPRs($metrics, $history, $family);

            $logUnit = $log->liftSets->first()->unit ?? 'lbs';
            $prs = $this->prDetectionService->shapeDetailedPRs(
                $detected['prs'],
                $logUnit,
                $log->liftSets->count()
            );

            foreach ($prs as $pr) {
                $rows[] = [
                    'user_id' => $log->user_id,
                    'exercise_id' => $log->exercise_id,
                    'lift_log_id' => $log->id,
                    'pr_type' => $pr['type'],
                    'rep_count' => $pr['rep_count'] ?? null,
                    'weight' => $pr['weight'] ?? null,
                    'pr_slot' => $pr['slot'],
                    'unit' => $pr['unit'] ?? $logUnit,
                    'value' => $pr['value'],
                    'previous_pr_id' => null, // linked after insert
                    'previous_value' => $pr['previous_value'] ?? null,
                    'achieved_at' => $log->logged_at,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $chainKeys[] = $this->chainKeyForPr($pr);
            }

            $prCounts[$log->id] = count($prs);

            // Fold this log into the running history for the next log's comparison.
            $this->prDetectionService->foldMetricsIntoHistory($history, $metrics, $family);
        }

        return [$rows, $chainKeys, $prCounts];
    }

    /**
     * Set is_pr=true + pr_count for the given logs (logId => count, all counts > 0) in ONE UPDATE
     * using a CASE expression for pr_count. Logs not in this map were already reset to 0/false.
     *
     * @param array<int,int> $countsByLogId
     */
    private function applyPrCountFlags(array $countsByLogId): void
    {
        if (empty($countsByLogId)) {
            return;
        }

        $ids = array_keys($countsByLogId);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $case = 'CASE id';
        $caseBindings = [];
        foreach ($countsByLogId as $id => $count) {
            $case .= ' WHEN ? THEN ?';
            $caseBindings[] = $id;
            $caseBindings[] = $count;
        }
        $case .= ' END';

        $table = (new LiftLog())->getTable();
        $sql = "UPDATE {$table} SET is_pr = 1, pr_count = {$case}, updated_at = ? WHERE id IN ({$placeholders})";
        $bindings = array_merge($caseBindings, [now()], $ids);

        DB::update($sql, $bindings);
    }

    /**
     * The supersession chain of a shaped PR item: its type and slot (#120), the same for every PR type.
     */
    private function chainKeyForPr(array $pr): string
    {
        return $pr['type'] . '|' . $pr['slot'];
    }
}
