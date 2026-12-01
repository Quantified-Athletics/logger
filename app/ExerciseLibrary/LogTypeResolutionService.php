<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Re-resolves the standard library's log types after a rules change (#84 S2), through its history. Each
 * standard row without an override whose stored `log_type` differs from what the rules now derive is
 * saved again, so `ExerciseLogTypeMaterialiser` resolves it, and the change is written to
 * `exercise_library_changes` with a version bump: the export, pull and `since=` clients see it.
 *
 * The materialiser's PR family guard applies: a row with lift logs whose new log type is in another PR
 * family keeps its stored log type as the override, recorded the same way, and reported as kept.
 *
 * With `$check` every write is rolled back, so the report is exactly what the real run would do.
 */
class LogTypeResolutionService
{
    public const REASON = 'log type rules changed';

    public function __construct(
        private LogTypeRules $rules,
        private ExerciseLogTypeMaterialiser $materialiser,
        private ExerciseLibraryHistoryService $history,
    ) {}

    /**
     * @return array{
     *     resolved: list<array{id: string, from: ?string, to: string}>,
     *     kept: list<array{id: string, kept: string, derived: string}>
     * }
     */
    public function resolve(bool $check = false): array
    {
        $report = ['resolved' => [], 'kept' => []];

        DB::beginTransaction();

        try {
            foreach ($this->stale() as $exercise) {
                $from = $exercise->log_type;
                $before = $this->history->record($exercise);

                $exercise->disableLogging();
                $exercise->save();
                $exercise->enableLogging();

                if (! $exercise->wasChanged()) {
                    continue;
                }

                if ($exercise->keptLogType !== null) {
                    $report['kept'][] = $exercise->keptLogType;
                } else {
                    $report['resolved'][] = ['id' => $exercise->canonical_name, 'from' => $from, 'to' => $exercise->log_type];
                }

                activity()
                    ->performedOn($exercise)
                    ->event('updated')
                    ->withProperties([
                        'attributes' => ['log_type' => $exercise->log_type, 'log_type_override' => $exercise->log_type_override],
                        'old' => ['log_type' => $from, 'log_type_override' => null],
                    ])
                    ->log(self::REASON);

                $this->history->write(
                    'update',
                    $exercise->canonical_name,
                    $before,
                    $this->history->record($exercise),
                    null,
                    self::REASON,
                    ExerciseLibraryChangeSource::Command,
                    null,
                );
            }
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        $check ? DB::rollBack() : DB::commit();

        return $report;
    }

    /**
     * The standard rows without an override whose stored log type is not what the rules derive now.
     *
     * @return list<Exercise>
     */
    private function stale(): array
    {
        return Exercise::query()
            ->standard()
            ->where(fn ($query) => $query->whereNull('log_type_override')->orWhere('log_type_override', ''))
            ->orderBy('canonical_name')
            ->orderBy('id')
            ->get()
            ->filter(fn (Exercise $exercise): bool => $exercise->log_type !== $this->rules->derive($this->materialiser->record($exercise)))
            ->values()
            ->all();
    }
}
