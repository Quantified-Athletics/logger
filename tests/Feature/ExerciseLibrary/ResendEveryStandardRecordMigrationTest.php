<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryHistoryService;
use App\ExerciseLibrary\ExerciseLibraryPullService;
use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #162: after the limits migrations, one `update` change row per live standard record, so a pull since
 * any earlier version brings every standard record whole.
 */
class ResendEveryStandardRecordMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_07_150000_resend_every_standard_record_after_limits_move.php';

    private const REASON = 'Exercise limits moved onto the record (Cue 4.0); every record re-sent';

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    private function seedLibrary(): int
    {
        Exercise::factory()->create(['canonical_name' => 'back_squat', 'name' => 'Back Squat', 'user_id' => null, 'min_weeks_between' => 0]);
        Exercise::factory()->create(['canonical_name' => 'deadlift', 'name' => 'Deadlift', 'user_id' => null, 'min_weeks_between' => 0, 'weekly_limit' => 1]);
        Exercise::factory()->create(['canonical_name' => 'pull_up', 'name' => 'Pull-Up', 'user_id' => null]);
        Exercise::factory()->create(['canonical_name' => 'old_row', 'name' => 'Old Row', 'user_id' => null])->delete();
        $user = User::factory()->create();
        Exercise::factory()->create(['canonical_name' => 'my_squat', 'name' => 'My Squat', 'user_id' => $user->id]);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Exercise::factory()->create(['canonical_name' => 'cove_carry', 'name' => 'Cove Carry', 'user_id' => null, 'gym_id' => 'the-cove']);

        $history = app(ExerciseLibraryHistoryService::class);
        $history->write('update', 'pull_up', null, ['id' => 'pull_up'], null, 'an earlier change', ExerciseLibraryChangeSource::Command, null);

        return ExerciseLibraryChange::currentVersion();
    }

    #[Test]
    public function a_pull_since_an_earlier_version_returns_every_live_standard_record(): void
    {
        $since = $this->seedLibrary();

        $this->migration()->up();

        $answer = app(ExerciseLibraryPullService::class)->pull($since);

        $this->assertFalse($answer['full']);
        $this->assertSame([], $answer['merged']);
        $records = collect($answer['records'])->keyBy('id');
        $this->assertSame(['back_squat', 'deadlift', 'pull_up'], $records->keys()->all());

        foreach ($records as $record) {
            $this->assertArrayNotHasKey('maxPerWeek', $record);
            $this->assertArrayNotHasKey('repeatCooldown', $record);
            $this->assertArrayNotHasKey('suggestionCount', $record);
            $this->assertArrayNotHasKey('suggestionPeriod', $record);
        }
        $this->assertSame(0, $records['back_squat']['minWeeksBetween']);
        $this->assertSame(0, $records['deadlift']['minWeeksBetween']);
        $this->assertSame(1, $records['deadlift']['weeklyLimit']);
        $this->assertNull($records['pull_up']['minWeeksBetween'] ?? null);
    }

    #[Test]
    public function it_writes_one_update_row_per_live_standard_record_holding_the_export(): void
    {
        $since = $this->seedLibrary();

        $this->migration()->up();

        $rows = ExerciseLibraryChange::query()->where('id', '>', $since)->orderBy('canonical_name')->get();
        $this->assertSame(['back_squat', 'deadlift', 'pull_up'], $rows->pluck('canonical_name')->all());

        $pulled = collect(app(ExerciseLibraryPullService::class)->pull(null)['records'])->keyBy('id');
        foreach ($rows as $row) {
            $this->assertSame('update', $row->op);
            $this->assertSame(ExerciseLibraryChangeSource::Migration->value, $row->source);
            $this->assertSame(self::REASON, $row->reason);
            $this->assertNull($row->before);
            $this->assertNull($row->gym_id);
            $this->assertNull($row->user_id);
            $this->assertEquals($pulled[$row->canonical_name], $row->after);
        }
    }

    #[Test]
    public function down_deletes_exactly_the_rows_it_wrote(): void
    {
        $since = $this->seedLibrary();
        $migration = $this->migration();

        $migration->up();
        $migration->down();

        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
        $this->assertSame(1, ExerciseLibraryChange::query()->count());
        $this->assertSame('an earlier change', ExerciseLibraryChange::query()->value('reason'));
    }

    #[Test]
    public function an_empty_library_writes_nothing(): void
    {
        $this->migration()->up();

        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }
}
