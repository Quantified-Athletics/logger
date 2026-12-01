<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Services\PR\PrEngine;

/**
 * A read-only report of the standard exercises' log types (#81 S5): each row's override, the log type
 * the rules derive from its record fields, the resolved log type, whether override and derived are in
 * the same PR family, and its lift-log count. It reads only: one query for the rows with their counts.
 *
 * The lift-log count includes soft-deleted logs, as the PR family guard does
 * (`ExerciseLogTypeMaterialiser`): a log restored later is still in the family it was logged in.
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
     *     rows: list<array{canonical_name: ?string, override: ?string, derived: string, resolved: string, same_family: ?bool, lift_logs: int}>,
     *     counts: array{standard: int, overridden: int, override_equals_derived: int, override_in_same_family: int, override_in_other_family: int, override_in_other_family_with_lift_logs: int}
     * }
     */
    public function report(): array
    {
        $rows = Exercise::query()
            ->standard()
            ->withCount(['liftLogs as lift_logs_count' => fn ($query) => $query->withTrashed()])
            ->orderBy('canonical_name')
            ->orderBy('id')
            ->get()
            ->map(fn (Exercise $exercise): array => $this->row($exercise))
            ->values()
            ->all();

        return ['rows' => $rows, 'counts' => $this->counts($rows)];
    }

    /**
     * @return array{canonical_name: ?string, override: ?string, derived: string, resolved: string, same_family: ?bool, lift_logs: int}
     */
    private function row(Exercise $exercise): array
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
        ];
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
}
