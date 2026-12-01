<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #88 S3: a library op's `set logType` is compared against the record's `logType`, which is the
 * override. On a standard row whose override is null and whose resolved log type is X, `set logType: X`
 * is a change: it adds the override, counts as `updated` and writes a history row.
 */
class SetLogTypeComparesAgainstTheOverrideTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array<string, mixed>>  $ops
     * @return array<string, mixed>
     */
    private function apply(array $ops): array
    {
        return app(ExerciseLibraryOpsService::class)->apply(['ops' => $ops], false, ExerciseLibraryChangeSource::Command);
    }

    private function standardRow(string $canonicalName): Exercise
    {
        return Exercise::query()->global()->where('canonical_name', $canonicalName)->sole();
    }

    private function derivedPress(): void
    {
        $this->apply([
            ['op' => 'add', 'id' => 'press', 'set' => ['name' => 'Press', 'equipment' => ['barbell']], 'reason' => 'new'],
        ]);

        $this->assertSame('barbell', $this->standardRow('press')->log_type);
        $this->assertNull($this->standardRow('press')->log_type_override);
    }

    #[Test]
    public function setting_the_resolved_log_type_on_a_row_without_an_override_adds_the_override(): void
    {
        $this->derivedPress();
        $historyBefore = ExerciseLibraryChange::query()->count();

        $report = $this->apply([
            ['op' => 'update', 'id' => 'press', 'set' => ['logType' => 'barbell'], 'reason' => 'pin the log type'],
        ]);

        $this->assertSame(1, $report['updated']);
        $this->assertSame(0, $report['unchanged']);

        $press = $this->standardRow('press');
        $this->assertSame('barbell', $press->log_type_override);
        $this->assertSame('barbell', $press->log_type);

        $this->assertSame($historyBefore + 1, ExerciseLibraryChange::query()->count());
        $change = ExerciseLibraryChange::query()->latest('id')->first();
        $this->assertSame('update', $change->op);
        $this->assertSame('press', $change->canonical_name);
        $this->assertArrayHasKey('logType', $change->before);
        $this->assertNull($change->before['logType']);
        $this->assertSame('barbell', $change->after['logType']);
    }

    #[Test]
    public function setting_the_same_override_again_is_unchanged(): void
    {
        $this->derivedPress();
        $op = ['op' => 'update', 'id' => 'press', 'set' => ['logType' => 'barbell'], 'reason' => 'pin the log type'];
        $this->apply([$op]);
        $historyBefore = ExerciseLibraryChange::query()->count();

        $report = $this->apply([$op]);

        $this->assertSame(0, $report['updated']);
        $this->assertSame(1, $report['unchanged']);
        $this->assertSame($historyBefore, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function setting_null_on_a_row_without_an_override_is_unchanged(): void
    {
        $this->derivedPress();
        $historyBefore = ExerciseLibraryChange::query()->count();

        $report = $this->apply([
            ['op' => 'update', 'id' => 'press', 'set' => ['logType' => null], 'reason' => 'derive it'],
        ]);

        $this->assertSame(0, $report['updated']);
        $this->assertSame(1, $report['unchanged']);
        $this->assertNull($this->standardRow('press')->log_type_override);
        $this->assertSame('barbell', $this->standardRow('press')->log_type);
        $this->assertSame($historyBefore, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function clearing_an_override_the_rules_give_anyway_is_a_change(): void
    {
        $this->derivedPress();
        $this->apply([
            ['op' => 'update', 'id' => 'press', 'set' => ['logType' => 'barbell'], 'reason' => 'pin the log type'],
        ]);

        $report = $this->apply([
            ['op' => 'update', 'id' => 'press', 'set' => ['logType' => null], 'reason' => 'derive it'],
        ]);

        $this->assertSame(1, $report['updated']);
        $this->assertNull($this->standardRow('press')->log_type_override);
        $this->assertSame('barbell', $this->standardRow('press')->log_type);

        $change = ExerciseLibraryChange::query()->latest('id')->first();
        $this->assertSame('barbell', $change->before['logType']);
        $this->assertNull($change->after['logType']);
    }
}
