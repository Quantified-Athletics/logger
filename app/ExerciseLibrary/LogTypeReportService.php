<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Services\PR\PrEngine;

/**
 * A read-only report of the standard exercises' log types (#81 S5): each row's stored `log_type`, the
 * log type the rules derive from its record fields now, and its lift-log count. A row whose stored log
 * type differs from the derived one is stale, for `exercise-library:resolve-log-types` to re-resolve. It
 * reads only: one query for the rows with their counts, one for the log types their logs fit.
 *
 * The lift-log count includes soft-deleted logs: a log restored later is still in the family it was
 * logged in. Each row also shows the log type its logs fit (#83, Cue L3.3): a lift log never changes a
 * standard row, so this is where a mismatch shows up for someone to fix through library ops.
 *
 * `gymReport()` does the same for the live gym rows (#83 S4), each derived on its layered record
 * (`GymLayeredRecord`): gym-only or a diff on a live standard row. It reads in three queries: the gym
 * rows with their counts, the standard rows under them, and the log types their logs fit.
 *
 * `driftReport()` (#96) lists, per exercise of any owner, its live lift logs whose `log_type` is in
 * another PR family than the exercise's log type: an exercise's log type decides how all its logs are
 * read, so these are the logs read in another family than they were entered in. It reads in two queries.
 */
class LogTypeReportService
{
    public function __construct(
        private LogTypeRules $rules,
        private ExerciseLogTypeMaterialiser $materialiser,
        private PrEngine $prEngine,
    ) {}

    /**
     * @return array{
     *     rows: list<array{canonical_name: ?string, log_type: ?string, derived: string, lift_logs: int, logs_fit: ?string}>,
     *     counts: array{standard: int, stale: int}
     * }
     */
    public function report(): array
    {
        $exercises = Exercise::query()
            ->standard()
            ->withCount(['liftLogs as lift_logs_count' => fn ($query) => $query->withTrashed()])
            ->orderBy('canonical_name')
            ->orderBy('id')
            ->get();
        $logsFit = $this->logsFit($exercises->all());

        $rows = $exercises
            ->map(fn (Exercise $exercise): array => $this->row($exercise, $logsFit[$exercise->id] ?? null))
            ->values()
            ->all();

        return ['rows' => $rows, 'counts' => [
            'standard' => count($rows),
            'stale' => count(array_filter($rows, fn (array $row): bool => $row['log_type'] !== $row['derived'])),
        ]];
    }

    /**
     * @return array{
     *     rows: list<array{gym: string, canonical_name: ?string, kind: string, log_type: ?string, derived: string, lift_logs: int, logs_fit: ?string}>,
     *     counts: array{gym_rows: int, gym_only: int, diff: int, stale: int, bodyweight: int, with_lift_logs: int}
     * }
     */
    public function gymReport(): array
    {
        $gymRows = Exercise::query()
            ->whereNotNull('gym_id')
            ->withCount(['liftLogs as lift_logs_count' => fn ($query) => $query->withTrashed()])
            ->orderBy('gym_id')
            ->orderBy('canonical_name')
            ->orderBy('id')
            ->get();

        $canonicalNames = $gymRows->pluck('canonical_name')->filter()->unique()->values()->all();
        $standards = $canonicalNames === [] ? collect() : Exercise::query()
            ->standard()
            ->whereIn('canonical_name', $canonicalNames)
            ->orderByDesc('id')
            ->get()
            ->keyBy('canonical_name');
        $logsFit = $this->logsFit($gymRows->all());

        $rows = $gymRows
            ->map(fn (Exercise $gymRow): array => $this->gymRow($gymRow, $standards->get($gymRow->canonical_name), $logsFit[$gymRow->id] ?? null))
            ->values()
            ->all();

        return ['rows' => $rows, 'counts' => [
            'gym_rows' => count($rows),
            'gym_only' => count(array_filter($rows, fn (array $row): bool => $row['kind'] === 'gym-only')),
            'diff' => count(array_filter($rows, fn (array $row): bool => $row['kind'] === 'diff')),
            'stale' => count(array_filter($rows, fn (array $row): bool => $row['log_type'] !== $row['derived'])),
            'bodyweight' => count(array_filter($rows, fn (array $row): bool => $row['derived'] === 'bodyweight')),
            'with_lift_logs' => count(array_filter($rows, fn (array $row): bool => $row['lift_logs'] > 0)),
        ]];
    }

    /**
     * @return array{
     *     drifted_logs: list<array{exercise_id: int, canonical_name: ?string, owner: string, log_type: ?string, lift_logs: int, other_family_lift_logs: int, other_family_log_types: list<string>}>
     * }
     */
    public function driftReport(): array
    {
        $groups = LiftLog::query()
            ->whereNotNull('log_type')
            ->where('log_type', '!=', '')
            ->selectRaw('exercise_id, log_type, count(*) as log_count')
            ->groupBy('exercise_id', 'log_type')
            ->toBase()
            ->get();

        $exercises = Exercise::withTrashed()
            ->whereIn('id', $groups->pluck('exercise_id')->unique()->values()->all())
            ->orderBy('canonical_name')
            ->orderBy('id')
            ->get();

        $drifted = [];
        foreach ($exercises as $exercise) {
            $ownGroups = $groups->where('exercise_id', $exercise->id);
            $otherFamily = $ownGroups->filter(fn (object $group): bool => ! $this->sameFamilyOrUnset((string) $group->log_type, $exercise->log_type));
            if ($otherFamily->isEmpty()) {
                continue;
            }

            $logTypes = $otherFamily->pluck('log_type')->map(fn (mixed $logType): string => (string) $logType)->sort()->values()->all();
            $drifted[] = [
                'exercise_id' => $exercise->id,
                'canonical_name' => $exercise->canonical_name,
                'owner' => $this->owner($exercise),
                'log_type' => $this->presentOrNull($exercise->log_type),
                'lift_logs' => (int) $ownGroups->sum('log_count'),
                'other_family_lift_logs' => (int) $otherFamily->sum('log_count'),
                'other_family_log_types' => $logTypes,
            ];
        }

        return ['drifted_logs' => $drifted];
    }

    /**
     * A log type with no exercise log type to compare against counts as fitting.
     */
    private function sameFamilyOrUnset(string $logType, ?string $exerciseLogType): bool
    {
        $exerciseLogType = $this->presentOrNull($exerciseLogType);

        return $exerciseLogType === null || $this->sameFamily($logType, $exerciseLogType);
    }

    private function owner(Exercise $exercise): string
    {
        if ($exercise->gym_id !== null) {
            return "gym:{$exercise->gym_id}";
        }

        return $exercise->user_id !== null ? "user:{$exercise->user_id}" : 'standard';
    }

    /**
     * @return array{gym: string, canonical_name: ?string, kind: string, log_type: ?string, derived: string, lift_logs: int, logs_fit: ?string}
     */
    private function gymRow(Exercise $gymRow, ?Exercise $standard, ?string $logsFit): array
    {
        $layered = GymLayeredRecord::of(
            $this->materialiser->record($gymRow),
            $standard === null ? null : $this->materialiser->record($standard),
        );

        return [
            'gym' => (string) $gymRow->gym_id,
            'canonical_name' => $gymRow->canonical_name,
            'kind' => $standard === null ? 'gym-only' : 'diff',
            'log_type' => $this->presentOrNull($gymRow->getAttributes()['log_type'] ?? null),
            'derived' => $this->rules->resolve($layered),
            'lift_logs' => (int) $gymRow->lift_logs_count,
            'logs_fit' => $logsFit,
        ];
    }

    /**
     * @param  list<Exercise>  $exercises
     * @return array<int, string>
     */
    private function logsFit(array $exercises): array
    {
        $withLogs = array_values(array_map(
            fn (Exercise $exercise): int => $exercise->id,
            array_filter($exercises, fn (Exercise $exercise): bool => (int) $exercise->lift_logs_count > 0),
        ));

        return $this->materialiser->logTypesTheLogsFit($withLogs);
    }

    /**
     * @return array{canonical_name: ?string, log_type: ?string, derived: string, lift_logs: int, logs_fit: ?string}
     */
    private function row(Exercise $exercise, ?string $logsFit): array
    {
        return [
            'canonical_name' => $exercise->canonical_name,
            'log_type' => $this->presentOrNull($exercise->getAttributes()['log_type'] ?? null),
            'derived' => $this->rules->resolve($this->materialiser->record($exercise)),
            'lift_logs' => (int) $exercise->lift_logs_count,
            'logs_fit' => $logsFit,
        ];
    }

    private function presentOrNull(mixed $logType): ?string
    {
        return is_string($logType) && $logType !== '' ? $logType : null;
    }

    private function sameFamily(string $logType, string $exerciseLogType): bool
    {
        return $logType === $exerciseLogType
            || $this->prEngine->resolveFamilyForLogType($logType) === $this->prEngine->resolveFamilyForLogType($exerciseLogType);
    }
}
