<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Services\PR\PrEngine;
use Illuminate\Support\Facades\Log;

/**
 * Materialises an exercise's resolved log type into `log_type` as it is saved (#81). The override is
 * `log_type_override`; without one, the log type rules (`LogTypeRules`) derive it from the row's record
 * fields. Readers inside Logger read `log_type`; the shared record other apps read carries only the
 * override (#88, `RecordFields::recordColumn()`).
 *
 * A writer that sets `log_type` itself, without touching `log_type_override`, writes the override: so
 * every writer from before the override column keeps working.
 *
 * A gym's row resolves on its layered record (#83, Cue Y2, `GymLayeredRecord`): a gym diff row's fields
 * over those of the live standard row on its `canonical_name`, with the gym's override, else the
 * standard's override (never the standard's resolved log type), else the rules. A gym row with no live
 * standard row is gym-only and resolves on its own record. `log_type_override` keeps holding only the
 * gym's own override, which is what the gym feed reads.
 *
 * The PR family guard (Cue L2, L3.3): when no override is written in the save, a gym row's log type
 * isn't the standard's override, the row has lift logs and the newly derived log type is in another PR family than the
 * stored one, the stored one is kept by writing it as the override. A gym row with no stored log type
 * compares with the log type its logs fit instead (`logTypeTheLogsFit`). The kept log type is put on the
 * row (`Exercise::$keptLogType`) for the library ops' report, and logged. A lift log stored in another
 * PR family than its exercise's log type runs the same rule on an athlete's row (`guardLoggedLogType`);
 * a lift log never changes a gym's row (#80).
 *
 * A standard row and its gym rows stay consistent (#83 S2, Logger principle 33): saving or deleting a
 * standard row re-resolves the live gym rows on its `canonical_name`, in any gym (`reresolveGymRowsOn`),
 * with an activity log entry but no change row, since the gym's own record is unchanged (#91).
 */
class ExerciseLogTypeMaterialiser
{
    public function __construct(
        private LogTypeRules $rules,
        private PrEngine $prEngine,
    ) {}

    public function materialise(Exercise $exercise): void
    {
        $exercise->keptLogType = null;

        if ($exercise->exists && ! $this->holdsBothLogTypeColumns($exercise)) {
            return;
        }

        if ($exercise->isDirty('log_type') && ! $exercise->isDirty('log_type_override')) {
            $exercise->log_type_override = $this->presentOrNull($exercise->log_type);
        }

        $exercise->log_type_override = $this->presentOrNull($exercise->log_type_override);
        $record = $this->resolvableRecord($exercise);
        $resolved = $this->rules->resolve($record);

        $standardOverrideDecides = $exercise->gym_id !== null && $this->presentOrNull($record['logType']) !== null;
        if ($exercise->exists && ! $exercise->isDirty('log_type_override') && ! $standardOverrideDecides) {
            $stored = $this->presentOrNull($exercise->getOriginal('log_type'));
            if ($stored === null && $exercise->gym_id !== null) {
                $stored = $this->logTypeTheLogsFit($exercise);
            }

            if ($stored !== null && $this->crossesPrFamily($stored, $resolved) && $this->hasLiftLogs($exercise)) {
                $this->keep($exercise, $stored, $resolved, 'the rules now derive');

                return;
            }
        }

        $exercise->log_type = $resolved;
    }

    /**
     * Re-resolve the live gym rows layered on a standard row that was just saved or deleted, when
     * something they read from it changed: its record fields, its override, its `canonical_name`,
     * whether it is live or, as on a promote, whether it is standard. A gym row with its own override is left alone; the others are saved,
     * and only when their log type changes. The activity log records that change; the change history does not, because the gym's own
     * record (`GymExerciseRecordService::feedRecord`) is unchanged (#91).
     */
    public function reresolveGymRowsOn(Exercise $standard): void
    {
        if ($standard->user_id !== null || $standard->gym_id !== null) {
            return;
        }

        $canonicalNames = $this->canonicalNamesItsGymRowsMayHold($standard);
        if ($canonicalNames === []) {
            return;
        }

        $gymRows = Exercise::query()
            ->whereNotNull('gym_id')
            ->whereIn('canonical_name', $canonicalNames)
            ->where(fn ($query) => $query->whereNull('log_type_override')->orWhere('log_type_override', ''))
            ->get();

        foreach ($gymRows as $gymRow) {
            $gymRow->save();
        }
    }

    /**
     * A lift log stored in another PR family than its exercise's log type, on an athlete's exercise
     * without an override: the log type the exercise's logs fit becomes its override when it is in another
     * PR family too. A gym's row is never changed by a log (#80): its log type comes from its record, and
     * each log on it is read by its own `log_type`. A standard row changes only through its history, never
     * through a log: there the mismatch is only logged, and the log-type report shows the log type its logs
     * fit.
     */
    public function guardLoggedLogType(LiftLog $liftLog): void
    {
        $logType = $this->presentOrNull($liftLog->log_type);
        if ($logType === null) {
            return;
        }

        $exercise = Exercise::withTrashed()->find($liftLog->exercise_id);
        if ($exercise === null || $exercise->gym_id !== null || $this->presentOrNull($exercise->log_type_override) !== null) {
            return;
        }

        $resolved = $this->presentOrNull($exercise->log_type) ?? $this->rules->resolve($this->resolvableRecord($exercise));
        if (! $this->crossesPrFamily($logType, $resolved)) {
            return;
        }

        if ($exercise->isStandard()) {
            Log::warning("Standard exercise {$exercise->canonical_name} (#{$exercise->id}) resolves to log type {$resolved}, "
                ."but lift log #{$liftLog->id} was stored as {$logType}, another PR family. Fix it through library ops if needed.");

            return;
        }

        $kept = $this->logTypeTheLogsFit($exercise);
        if ($kept === null || ! $this->crossesPrFamily($kept, $resolved)) {
            return;
        }

        $this->keep($exercise, $kept, $resolved, 'it resolves to');
        $exercise->save();
    }

    /**
     * The record the rules resolve the row on, with its override as `logType`: for a gym row, its
     * layered record.
     *
     * @return array<string, mixed>
     */
    public function resolvableRecord(Exercise $exercise): array
    {
        $record = [...$this->record($exercise), 'logType' => $this->presentOrNull($exercise->log_type_override)];

        if ($exercise->gym_id === null) {
            return $record;
        }

        return GymLayeredRecord::of($record, $this->standardRecordUnder($exercise));
    }

    /**
     * The row's record fields under their record names, as the rules read them.
     *
     * @return array<string, mixed>
     */
    public function record(Exercise $exercise): array
    {
        $record = [];

        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($field === 'logType' || $definition['column'] === null
                || ! in_array($definition['kind'], [RecordFields::KIND_LIST, RecordFields::KIND_STRING], true)) {
                continue;
            }

            $record[$field] = $exercise->getAttribute($definition['column']);
        }

        return $record;
    }

    /**
     * The most frequent log type among the row's lift logs (ties: the most recent log's), soft-deleted
     * logs included; null when no log holds one (Cue L3.3).
     */
    public function logTypeTheLogsFit(Exercise $exercise): ?string
    {
        if (! $exercise->exists) {
            return null;
        }

        return $this->logTypesTheLogsFit([$exercise->id])[$exercise->id] ?? null;
    }

    /**
     * `logTypeTheLogsFit` for many rows in one query, keyed by exercise id; a row whose logs hold no log
     * type is left out.
     *
     * @param  list<int>  $exerciseIds
     * @return array<int, string>
     */
    public function logTypesTheLogsFit(array $exerciseIds): array
    {
        if ($exerciseIds === []) {
            return [];
        }

        $groups = LiftLog::withTrashed()
            ->whereIn('exercise_id', $exerciseIds)
            ->whereNotNull('log_type')
            ->where('log_type', '!=', '')
            ->selectRaw('exercise_id, log_type, count(*) as log_count, max(logged_at) as latest_logged_at, max(id) as latest_id')
            ->groupBy('exercise_id', 'log_type')
            ->orderByDesc('log_count')
            ->orderByDesc('latest_logged_at')
            ->orderByDesc('latest_id')
            ->toBase()
            ->get();

        $fit = [];
        foreach ($groups as $group) {
            $fit[(int) $group->exercise_id] ??= (string) $group->log_type;
        }

        return $fit;
    }

    /**
     * The `canonical_name`s whose gym rows a standard row's save or delete may re-resolve: none when
     * nothing they read from it changed.
     *
     * @return list<string>
     */
    private function canonicalNamesItsGymRowsMayHold(Exercise $standard): array
    {
        $columnsTheyRead = ['log_type_override', 'canonical_name', 'deleted_at', 'user_id'];
        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($field !== 'logType' && $definition['column'] !== null
                && in_array($definition['kind'], [RecordFields::KIND_LIST, RecordFields::KIND_STRING], true)) {
                $columnsTheyRead[] = $definition['column'];
            }
        }

        $deleted = $standard->trashed();
        if (! $deleted && ! $standard->wasRecentlyCreated && ! $standard->wasChanged($columnsTheyRead)) {
            return [];
        }

        $previousName = $standard->wasChanged('canonical_name') ? ($standard->getPrevious()['canonical_name'] ?? null) : null;

        return array_values(array_unique(array_filter(
            [$standard->canonical_name, $previousName],
            fn (mixed $name): bool => is_string($name) && $name !== '',
        )));
    }

    /**
     * A row loaded with only some of its columns can't be resolved; it is saved as it is.
     */
    private function holdsBothLogTypeColumns(Exercise $exercise): bool
    {
        $attributes = $exercise->getAttributes();

        return array_key_exists('log_type', $attributes) && array_key_exists('log_type_override', $attributes);
    }

    /**
     * The live standard row's record under a gym row, with its override as `logType`, read in one query
     * by `canonical_name`; null for a gym-only row.
     *
     * @return array<string, mixed>|null
     */
    private function standardRecordUnder(Exercise $exercise): ?array
    {
        $standard = Exercise::query()->standard()->where('canonical_name', $exercise->canonical_name)->first();

        if ($standard === null) {
            return null;
        }

        return [...$this->record($standard), 'logType' => $this->presentOrNull($standard->log_type_override)];
    }

    private function keep(Exercise $exercise, string $kept, string $resolved, string $reason): void
    {
        $exercise->log_type_override = $kept;
        $exercise->log_type = $kept;
        $exercise->keptLogType = ['id' => $exercise->canonical_name, 'kept' => $kept, 'derived' => $resolved];

        Log::warning("Exercise {$exercise->canonical_name} (#{$exercise->id}) keeps log type {$kept} as its override: "
            ."{$reason} {$resolved}, another PR family, and it has lift logs.");
    }

    private function crossesPrFamily(string $stored, string $resolved): bool
    {
        return $stored !== $resolved
            && $this->prEngine->resolveFamilyForLogType($stored) !== $this->prEngine->resolveFamilyForLogType($resolved);
    }

    /**
     * Soft-deleted logs count: one restored later is still in the family it was logged in.
     */
    private function hasLiftLogs(Exercise $exercise): bool
    {
        return LiftLog::withTrashed()->where('exercise_id', $exercise->id)->exists();
    }

    private function presentOrNull(mixed $logType): ?string
    {
        return is_string($logType) && $logType !== '' ? $logType : null;
    }
}
