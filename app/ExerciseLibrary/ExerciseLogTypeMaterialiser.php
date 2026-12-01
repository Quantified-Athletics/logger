<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Services\PR\PrEngine;
use Illuminate\Support\Facades\Log;

/**
 * Materialises an exercise's resolved log type into `log_type` as it is saved (#81). The override is
 * `log_type_override`; without one, the log type rules (`LogTypeRules`) derive it from the row's record
 * fields. Every reader keeps reading `log_type`.
 *
 * A writer that sets `log_type` itself, without touching `log_type_override`, writes the override: so
 * every writer from before the override column keeps working. A gym's row is not resolved: its `log_type`
 * mirrors its override (null meaning the standard's), as it held the gym's log type before.
 *
 * The PR family guard (Cue L2, L3.3): when no override is written in the save, the row has lift logs and
 * the newly derived log type is in another PR family than the stored one, the stored one is kept by
 * writing it as the override. The kept log type is put on the row (`Exercise::$keptLogType`) for the
 * library ops' report, and logged.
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

        if ($exercise->gym_id !== null) {
            $this->mirrorGymLogType($exercise);

            return;
        }

        if ($exercise->isDirty('log_type') && ! $exercise->isDirty('log_type_override')) {
            $exercise->log_type_override = $this->presentOrNull($exercise->log_type);
        }

        $override = $this->presentOrNull($exercise->log_type_override);
        $exercise->log_type_override = $override;
        $resolved = $this->rules->resolve([...$this->record($exercise), 'logType' => $override]);

        $stored = $this->presentOrNull($exercise->getOriginal('log_type'));
        if ($exercise->exists && ! $exercise->isDirty('log_type_override') && $stored !== null
            && $this->crossesPrFamily($stored, $resolved) && $this->hasLiftLogs($exercise)) {
            $exercise->log_type_override = $stored;
            $exercise->log_type = $stored;
            $exercise->keptLogType = ['id' => $exercise->canonical_name, 'kept' => $stored, 'derived' => $resolved];

            Log::warning("Exercise {$exercise->canonical_name} (#{$exercise->id}) keeps log type {$stored} as its override: "
                ."the rules now derive {$resolved}, another PR family, and it has lift logs.");

            return;
        }

        $exercise->log_type = $resolved;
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
     * A row loaded with only some of its columns can't be resolved; it is saved as it is.
     */
    private function holdsBothLogTypeColumns(Exercise $exercise): bool
    {
        $attributes = $exercise->getAttributes();

        return array_key_exists('log_type', $attributes) && array_key_exists('log_type_override', $attributes);
    }

    private function mirrorGymLogType(Exercise $exercise): void
    {
        if ($exercise->isDirty('log_type_override')) {
            $exercise->log_type = $this->presentOrNull($exercise->log_type_override);
        } elseif ($exercise->isDirty('log_type')) {
            $exercise->log_type_override = $this->presentOrNull($exercise->log_type);
        }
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
