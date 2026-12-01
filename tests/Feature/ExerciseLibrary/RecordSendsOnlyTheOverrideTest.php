<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\RecordFields;
use App\Models\Exercise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #88 S1: the shared record's `logType` is read from and written to one column, `log_type_override`.
 * A standard row without an override builds a record with `logType: null`; `log_type` keeps the
 * resolved value. The export keeps its `log_type` key, now holding the override.
 */
class RecordSendsOnlyTheOverrideTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function apply(array $ops): void
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => $ops], false, ExerciseLibraryChangeSource::Command);
    }

    private function standardRow(string $canonicalName): Exercise
    {
        return Exercise::query()->global()->where('canonical_name', $canonicalName)->sole();
    }

    /**
     * One standard row with no override (`press`, derived `barbell`) and one with (`carry`, `weighted-carry`).
     */
    private function derivedAndOverridden(): void
    {
        $this->apply([
            ['op' => 'add', 'id' => 'press', 'set' => ['name' => 'Press', 'equipment' => ['barbell']], 'reason' => 'new'],
            [
                'op' => 'add', 'id' => 'carry',
                'set' => ['name' => 'Carry', 'logType' => 'weighted-carry', 'equipment' => ['kettlebells'], 'motion' => 'carry'],
                'reason' => 'new',
            ],
        ]);

        $this->assertSame('barbell', $this->standardRow('press')->log_type);
        $this->assertNull($this->standardRow('press')->log_type_override);
        $this->assertSame('weighted-carry', $this->standardRow('carry')->log_type);
        $this->assertSame('weighted-carry', $this->standardRow('carry')->log_type_override);
    }

    #[Test]
    public function the_record_reads_and_writes_log_type_in_the_override_column(): void
    {
        $this->assertSame('log_type_override', RecordFields::recordColumn('logType'));
        $this->assertSame('name', RecordFields::recordColumn('name'));
        $this->assertSame('former_ids', RecordFields::recordColumn('formerIds'));
        $this->assertNull(RecordFields::recordColumn('aliases'));
        $this->assertFalse(method_exists(RecordFields::class, 'writeColumn'));
        $this->assertFalse(defined(RecordFields::class.'::WRITE_COLUMNS'));
    }

    #[Test]
    public function the_export_key_for_log_type_stays_log_type(): void
    {
        $this->assertSame('log_type', RecordFields::SETTABLE['logType']['column']);
        $this->assertContains('log_type', RecordFields::exportKeys());
        $this->assertNotContains('log_type_override', RecordFields::exportKeys());
    }

    #[Test]
    public function a_record_carries_the_override_or_null(): void
    {
        $this->derivedAndOverridden();
        $export = app(ExerciseLibraryExportService::class);

        $this->assertNull($export->record($this->standardRow('press'))['logType']);
        $this->assertSame('weighted-carry', $export->record($this->standardRow('carry'))['logType']);

        $records = collect($export->standardRecords())->keyBy('id');
        $this->assertNull($records['press']['logType']);
        $this->assertSame('weighted-carry', $records['carry']['logType']);
    }

    #[Test]
    public function an_export_row_carries_the_override_or_null_under_log_type(): void
    {
        $this->derivedAndOverridden();

        $rows = collect(app(ExerciseLibraryExportService::class)->standardExercises())->keyBy('canonical_name');

        $this->assertArrayHasKey('log_type', $rows['press']);
        $this->assertArrayNotHasKey('log_type_override', $rows['press']);
        $this->assertNull($rows['press']['log_type']);
        $this->assertSame('weighted-carry', $rows['carry']['log_type']);
        $this->assertSame(RecordFields::exportKeys(), array_slice(array_keys($rows['press']), 1));
    }
}
