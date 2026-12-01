<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * Builds the log type data migration (#84 S1) as one library-ops document, as `exercise-library:apply`
 * reads it. It reads only.
 *
 * First the renames: equipment carries the implement count (Cue §15.2), so each standard row's equipment
 * values are renamed from its resolved log type, within the same implement only and in every item,
 * either-or groups included: `single-dumbbell` and `weighted-carry-1-db` rows take `dumbbells` to
 * `dumbbell`; `kettlebell` and `weighted-carry-1-kb` rows `kettlebells` to `kettlebell`;
 * `weighted-carry-2-kb` rows `kettlebell` to `kettlebells`. Then the trims: each row whose override equals
 * what the rules derive from its renamed record gets `logType: null` (Cue L0).
 *
 * No row's resolved log type, the stored `log_type`, may change. The renames are decided from it, and a
 * rename after which the row would resolve to anything else is left out and reported as skipped: possible on
 * a row without an override, such as one not yet re-resolved after a rules change.
 */
class LogTypeMigrationOpsService
{
    public const SOURCE = 'exercise-library:log-types --ops (#84)';

    public const RENAME_REASON = 'implement count in equipment (Cue §15.2)';

    public const TRIM_REASON = 'log type now derived (Cue L0)';

    /**
     * Resolved log type => [the value renamed, the value it becomes].
     *
     * @var array<string, array{string, string}>
     */
    private const RENAMES = [
        'single-dumbbell' => ['dumbbells', 'dumbbell'],
        'weighted-carry-1-db' => ['dumbbells', 'dumbbell'],
        'kettlebell' => ['kettlebells', 'kettlebell'],
        'weighted-carry-1-kb' => ['kettlebells', 'kettlebell'],
        'weighted-carry-2-kb' => ['kettlebell', 'kettlebells'],
    ];

    public function __construct(
        private LogTypeRules $rules,
        private ExerciseLogTypeMaterialiser $materialiser,
    ) {}

    /**
     * @return array{
     *     document: array{source: string, ops: list<array{op: string, id: string, set: array<string, mixed>, reason: string}>},
     *     counts: array{renamed: int, trimmed: int, kept: int, skipped: int},
     *     skipped: list<string>
     * }
     */
    public function build(): array
    {
        $renames = [];
        $trims = [];
        $skipped = [];
        $kept = 0;

        $exercises = Exercise::query()->standard()->orderBy('canonical_name')->orderBy('id')->get();

        foreach ($exercises as $exercise) {
            $override = $this->presentOrNull($exercise->log_type_override);
            $record = $this->materialiser->record($exercise);
            $stored = (string) $exercise->log_type;

            $equipment = $this->renamed($record['equipment'] ?? null, $stored);
            if ($equipment !== ($record['equipment'] ?? null)) {
                $renamedRecord = [...$record, 'equipment' => $equipment];
                if ($this->rules->resolve([...$renamedRecord, 'logType' => $override]) === $stored) {
                    $renames[] = $this->op($exercise->canonical_name, ['equipment' => $equipment], self::RENAME_REASON);
                    $record = $renamedRecord;
                } else {
                    $skipped[] = $exercise->canonical_name;
                }
            }

            if ($override === null) {
                continue;
            }

            if ($override === $stored && $this->rules->derive($record) === $override) {
                $trims[] = $this->op($exercise->canonical_name, ['logType' => null], self::TRIM_REASON);
            } else {
                $kept++;
            }
        }

        return [
            'document' => ['source' => self::SOURCE, 'ops' => [...$renames, ...$trims]],
            'counts' => ['renamed' => count($renames), 'trimmed' => count($trims), 'kept' => $kept, 'skipped' => count($skipped)],
            'skipped' => $skipped,
        ];
    }

    /**
     * The equipment with the row's implement value renamed in every item, either-or groups included; a
     * value the rename doubles within one list is kept once. Unchanged when the log type renames nothing.
     */
    private function renamed(mixed $equipment, string $logType): mixed
    {
        if (! is_array($equipment) || ! isset(self::RENAMES[$logType])) {
            return $equipment;
        }

        [$from, $to] = self::RENAMES[$logType];
        if (! $this->holds($equipment, $from)) {
            return $equipment;
        }

        return $this->renamedList($equipment, $from, $to);
    }

    /**
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    private function renamedList(array $items, string $from, string $to): array
    {
        $renamed = [];
        foreach ($items as $item) {
            $item = is_array($item) ? $this->renamedList($item, $from, $to) : ($item === $from ? $to : $item);
            if (! in_array($item, $renamed, true)) {
                $renamed[] = $item;
            }
        }

        return $renamed;
    }

    /**
     * @param  list<mixed>  $items
     */
    private function holds(array $items, string $value): bool
    {
        foreach ($items as $item) {
            if ($item === $value || (is_array($item) && in_array($value, $item, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $set
     * @return array{op: string, id: string, set: array<string, mixed>, reason: string}
     */
    private function op(string $id, array $set, string $reason): array
    {
        return ['op' => 'update', 'id' => $id, 'set' => $set, 'reason' => $reason];
    }

    private function presentOrNull(mixed $logType): ?string
    {
        return is_string($logType) && $logType !== '' ? $logType : null;
    }
}
