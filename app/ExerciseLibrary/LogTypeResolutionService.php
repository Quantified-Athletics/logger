<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Re-resolves the standard library's log types after a rules change (#84 S2), through its history. Each
 * standard row whose stored `log_type` differs from what the rules now derive is
 * saved again, so `ExerciseLogTypeMaterialiser` resolves it, and the change is written to
 * `exercise_library_changes` with a version bump: the export, pull and `since=` clients see it.
 *
 * A row with lift logs takes its new log type too, in any PR family (#96); its PRs are rebuilt once
 * the run commits, once per changed row (`LogTypeChangePrRebuilder`).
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
     * @return array{resolved: list<array{id: string, from: ?string, to: string}>}
     */
    public function resolve(bool $check = false): array
    {
        $report = ['resolved' => []];

        DB::beginTransaction();

        try {
            foreach ($this->stale() as $exercise) {
                $from = $this->stored($exercise);
                $before = $this->history->record($exercise);

                $exercise->disableLogging();
                $exercise->save();
                $exercise->enableLogging();

                if (! $exercise->wasChanged()) {
                    continue;
                }

                $report['resolved'][] = ['id' => $exercise->canonical_name, 'from' => $from, 'to' => $this->stored($exercise)];

                activity()
                    ->performedOn($exercise)
                    ->event('updated')
                    ->withProperties([
                        'attributes' => ['log_type' => $this->stored($exercise)],
                        'old' => ['log_type' => $from],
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
     * The standard rows whose stored log type is not what the rules derive now.
     *
     * @return list<Exercise>
     */
    private function stale(): array
    {
        return Exercise::query()
            ->standard()
            ->orderBy('canonical_name')
            ->orderBy('id')
            ->get()
            ->filter(fn (Exercise $exercise): bool => $this->stored($exercise) !== $this->rules->resolve($this->materialiser->record($exercise)))
            ->values()
            ->all();
    }

    /**
     * The row's stored `log_type` column, not the log type the model works out on read (#141).
     */
    private function stored(Exercise $exercise): ?string
    {
        return $exercise->getAttributes()['log_type'] ?? null;
    }
}
