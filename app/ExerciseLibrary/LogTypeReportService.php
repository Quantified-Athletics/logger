<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Services\PR\PrEngine;

/**
 * A read-only report of the standard exercises' log types (#81 S5): each row's override, the log type
 * the rules derive from its record fields, the resolved log type, whether override and derived are in
 * the same PR family, and its lift-log count. It reads only: one query for the rows with their counts, one for the log types their logs fit.
 *
 * The lift-log count includes soft-deleted logs: a log restored later is still in the family it was
 * logged in. Each row also shows the log type its logs fit (#83, Cue L3.3): a lift log never changes a
 * standard row, so this is where a mismatch shows up for someone to fix through library ops.
 *
 * `gymReport()` does the same for the live gym rows (#83 S4), each resolved on its layered record
 * (`GymLayeredRecord`): gym-only or a diff on a live standard row, the gym's override and the standard's.
 * It reads in three queries: the gym rows with their counts, the standard rows under them, and the log
 * types their logs fit.
 *
 * `driftReport()` (#96) lists, per exercise of any owner, its live lift logs whose `log_type` is in
 * another PR family than the exercise's resolved log type: an exercise's log type decides how all its
 * logs are read, so these are the logs read in another family than they were entered in. It also lists
 * every gym row with a `log_type_override`: Prism never sends a gym's log type, so a PR family guard
 * (removed in #96) wrote each of them, for the owner to clear by hand. It reads in three queries.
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
     *     rows: list<array{canonical_name: ?string, override: ?string, derived: string, resolved: string, same_family: ?bool, lift_logs: int, logs_fit: ?string}>,
     *     counts: array{standard: int, overridden: int, override_equals_derived: int, override_in_same_family: int, override_in_other_family: int, override_in_other_family_with_lift_logs: int}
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

        return ['rows' => $rows, 'counts' => $this->counts($rows)];
    }

    /**
     * @return array{
     *     rows: list<array{gym: string, canonical_name: ?string, kind: string, gym_override: ?string, standard_override: ?string, derived: string, resolved: string, lift_logs: int, logs_fit: ?string}>,
     *     counts: array{gym_rows: int, gym_only: int, diff: int, resolved_by_gym_override: int, resolved_by_standard_override: int, resolved_by_rules: int, resolved_bodyweight_by_rules: int, with_lift_logs: int}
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

        return ['rows' => $rows, 'counts' => $this->gymCounts($rows)];
    }

    /**
     * @return array{
     *     drifted_logs: list<array{exercise_id: int, canonical_name: ?string, owner: string, log_type: ?string, lift_logs: int, other_family_lift_logs: int, other_family_log_types: list<string>}>,
     *     gym_overrides: list<array{exercise_id: int, gym: string, canonical_name: ?string, override: string, removed: bool}>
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

        $gymOverrides = Exercise::withTrashed()
            ->whereNotNull('gym_id')
            ->whereNotNull('log_type_override')
            ->where('log_type_override', '!=', '')
            ->orderBy('gym_id')
            ->orderBy('canonical_name')
            ->orderBy('id')
            ->get()
            ->map(fn (Exercise $gymRow): array => [
                'exercise_id' => $gymRow->id,
                'gym' => (string) $gymRow->gym_id,
                'canonical_name' => $gymRow->canonical_name,
                'override' => (string) $gymRow->log_type_override,
                'removed' => $gymRow->trashed(),
            ])
            ->values()
            ->all();

        return ['drifted_logs' => $drifted, 'gym_overrides' => $gymOverrides];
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
     * @return array{gym: string, canonical_name: ?string, kind: string, gym_override: ?string, standard_override: ?string, derived: string, resolved: string, lift_logs: int, logs_fit: ?string}
     */
    private function gymRow(Exercise $gymRow, ?Exercise $standard, ?string $logsFit): array
    {
        $gymOverride = $this->presentOrNull($gymRow->log_type_override);
        $standardOverride = $standard === null ? null : $this->presentOrNull($standard->log_type_override);
        $layered = GymLayeredRecord::of(
            [...$this->materialiser->record($gymRow), 'logType' => $gymOverride],
            $standard === null ? null : [...$this->materialiser->record($standard), 'logType' => $standardOverride],
        );

        return [
            'gym' => (string) $gymRow->gym_id,
            'canonical_name' => $gymRow->canonical_name,
            'kind' => $standard === null ? 'gym-only' : 'diff',
            'gym_override' => $gymOverride,
            'standard_override' => $standardOverride,
            'derived' => $this->rules->derive($layered),
            'resolved' => $this->rules->resolve($layered),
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
     * @return array{canonical_name: ?string, override: ?string, derived: string, resolved: string, same_family: ?bool, lift_logs: int, logs_fit: ?string}
     */
    private function row(Exercise $exercise, ?string $logsFit): array
    {
        $override = is_string($exercise->log_type_override) && $exercise->log_type_override !== ''
            ? $exercise->log_type_override
            : null;
        $derived = $this->rules->derive($this->materialiser->record($exercise));

        return [
            'canonical_name' => $exercise->canonical_name,
            'override' => $override,
            'derived' => $derived,
            'resolved' => $override ?? $derived,
            'same_family' => $override === null ? null : $this->sameFamily($override, $derived),
            'lift_logs' => (int) $exercise->lift_logs_count,
            'logs_fit' => $logsFit,
        ];
    }

    private function presentOrNull(mixed $logType): ?string
    {
        return is_string($logType) && $logType !== '' ? $logType : null;
    }

    private function sameFamily(string $override, string $derived): bool
    {
        return $override === $derived
            || $this->prEngine->resolveFamilyForLogType($override) === $this->prEngine->resolveFamilyForLogType($derived);
    }

    /**
     * @param  list<array{override: ?string, derived: string, same_family: ?bool, lift_logs: int}>  $rows
     * @return array{standard: int, overridden: int, override_equals_derived: int, override_in_same_family: int, override_in_other_family: int, override_in_other_family_with_lift_logs: int}
     */
    private function counts(array $rows): array
    {
        $overridden = array_filter($rows, fn (array $row): bool => $row['override'] !== null);
        $equal = array_filter($overridden, fn (array $row): bool => $row['override'] === $row['derived']);
        $sameFamily = array_filter($overridden, fn (array $row): bool => $row['override'] !== $row['derived'] && $row['same_family']);
        $otherFamily = array_filter($overridden, fn (array $row): bool => $row['same_family'] === false);

        return [
            'standard' => count($rows),
            'overridden' => count($overridden),
            'override_equals_derived' => count($equal),
            'override_in_same_family' => count($sameFamily),
            'override_in_other_family' => count($otherFamily),
            'override_in_other_family_with_lift_logs' => count(array_filter($otherFamily, fn (array $row): bool => $row['lift_logs'] > 0)),
        ];
    }

    /**
     * @param  list<array{kind: string, gym_override: ?string, standard_override: ?string, resolved: string, lift_logs: int}>  $rows
     * @return array{gym_rows: int, gym_only: int, diff: int, resolved_by_gym_override: int, resolved_by_standard_override: int, resolved_by_rules: int, resolved_bodyweight_by_rules: int, with_lift_logs: int}
     */
    private function gymCounts(array $rows): array
    {
        $byRules = array_filter($rows, fn (array $row): bool => $row['gym_override'] === null && $row['standard_override'] === null);

        return [
            'gym_rows' => count($rows),
            'gym_only' => count(array_filter($rows, fn (array $row): bool => $row['kind'] === 'gym-only')),
            'diff' => count(array_filter($rows, fn (array $row): bool => $row['kind'] === 'diff')),
            'resolved_by_gym_override' => count(array_filter($rows, fn (array $row): bool => $row['gym_override'] !== null)),
            'resolved_by_standard_override' => count(array_filter($rows, fn (array $row): bool => $row['gym_override'] === null && $row['standard_override'] !== null)),
            'resolved_by_rules' => count($byRules),
            'resolved_bodyweight_by_rules' => count(array_filter($byRules, fn (array $row): bool => $row['resolved'] === 'bodyweight')),
            'with_lift_logs' => count(array_filter($rows, fn (array $row): bool => $row['lift_logs'] > 0)),
        ];
    }
}
