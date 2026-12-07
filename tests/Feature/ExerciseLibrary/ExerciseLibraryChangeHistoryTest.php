<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\ExerciseMergeLog;
use App\Models\Role;
use App\Models\User;
use App\Services\ExerciseMergeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * L2 step 1 (#53): every standard-library change writes one row to the append-only
 * `exercise_library_changes`, in the same transaction as the change, with the record before and after
 * in the shared camelCase shape (`id` = `canonical_name`, `aliases`).
 */
class ExerciseLibraryChangeHistoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $opsFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->opsFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function opsFile(array $ops): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ops').'.json';
        file_put_contents($path, json_encode(['ops' => $ops]));
        $this->opsFiles[] = $path;

        return $path;
    }

    private function standard(string $canonicalName, string $name, string $logType = 'barbell'): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => $canonicalName,
            'name' => $name,
            'log_type' => $logType,
            'user_id' => null,
        ]);
    }

    #[Test]
    public function applying_an_ops_file_writes_one_row_per_op_with_before_and_after(): void
    {
        $squat = $this->standard('back_squat', 'Back Squat');
        $squat->update(['motion' => 'hinge']);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $squat->id, 'alias_name' => 'Squat']);
        $this->standard('strict_pull_up', 'Strict Pull-Up', 'bodyweight');
        $this->standard('pull_up', 'Pull-Up', 'bodyweight');

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([
            ['op' => 'add', 'id' => 'goblet_squat', 'set' => ['name' => 'Goblet Squat', 'equipment' => ['dumbbell']], 'reason' => 'a new squat'],
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat'],
            ['op' => 'merge', 'id' => 'pull_up', 'into' => 'strict_pull_up', 'reason' => 'one pull-up'],
        ])])->assertExitCode(0);

        $rows = ExerciseLibraryChange::query()->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame(['add', 'update', 'merge'], $rows->pluck('op')->all());
        $this->assertSame(['command'], $rows->pluck('source')->unique()->values()->all());
        $this->assertSame([null], $rows->pluck('user_id')->unique()->values()->all());

        [$add, $update, $merge] = $rows->all();

        $this->assertSame('goblet_squat', $add->canonical_name);
        $this->assertNull($add->before);
        $this->assertSame('goblet_squat', $add->after['id']);
        $this->assertSame('Goblet Squat', $add->after['name']);
        $this->assertSame(['dumbbell'], $add->after['equipment']);
        $this->assertArrayNotHasKey('logType', $add->after);
        $this->assertNull($add->into);
        $this->assertSame('a new squat', $add->reason);
        $this->assertNotNull($add->created_at);

        $this->assertSame('back_squat', $update->canonical_name);
        $this->assertSame('hinge', $update->before['motion']);
        $this->assertSame('squat', $update->after['motion']);
        $this->assertSame(['Squat'], $update->after['aliases']);
        $this->assertSame('squats squat', $update->reason);
        $this->assertNull($update->into);

        $this->assertSame('pull_up', $merge->canonical_name);
        $this->assertSame('strict_pull_up', $merge->into);
        $this->assertSame('pull_up', $merge->before['id']);
        $this->assertSame('strict_pull_up', $merge->after['id']);
        $this->assertContains('pull_up', $merge->after['formerIds']);
        $this->assertSame('one pull-up', $merge->reason);
    }

    #[Test]
    public function the_record_carries_every_record_field_in_camel_case(): void
    {
        $this->standard('back_squat', 'Back Squat');

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['weeklyLimit' => 2], 'reason' => 'twice a week'],
        ])])->assertExitCode(0);

        $after = ExerciseLibraryChange::query()->sole()->after;
        $this->assertSame(
            ['id', ...array_keys(\App\ExerciseLibrary\RecordFields::SETTABLE)],
            array_keys($after),
        );
        $this->assertSame(2, $after['weeklyLimit']);
    }

    #[Test]
    public function an_op_that_changes_nothing_writes_no_row(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $ops = $this->opsFile([
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat'],
        ]);

        $this->artisan('exercise-library:apply', ['--ops' => $ops])->assertExitCode(0);
        $this->artisan('exercise-library:apply', ['--ops' => $ops])->assertExitCode(0);

        $this->assertSame(1, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_refused_file_and_a_check_write_no_row(): void
    {
        $this->standard('back_squat', 'Back Squat');

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => ''],
        ])])->assertFailed();

        $this->artisan('exercise-library:apply', ['--check' => true, '--ops' => $this->opsFile([
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat'],
        ])])->assertExitCode(0);

        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_caller_passes_the_source_and_the_user(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $editor = User::factory()->create();

        app(ExerciseLibraryOpsService::class)->apply(
            ['ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'from prism']]],
            source: ExerciseLibraryChangeSource::Prism,
            user: $editor,
        );

        $row = ExerciseLibraryChange::query()->sole();
        $this->assertSame('prism', $row->source);
        $this->assertSame($editor->id, $row->user_id);
    }

    #[Test]
    public function a_failed_apply_keeps_no_row(): void
    {
        $this->standard('back_squat', 'Back Squat');

        try {
            app(ExerciseLibraryOpsService::class)->apply(
                ['ops' => [['op' => 'update', 'id' => 'missing', 'set' => ['motion' => 'squat'], 'reason' => 'r']]],
                source: ExerciseLibraryChangeSource::Command,
            );
            $this->fail('The ops should have been refused.');
        } catch (ExerciseLibraryOpsRefusedException) {
        }

        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function the_merge_tool_writes_a_merge_row_for_a_standard_target(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::factory()->create(['name' => 'Admin']));
        $owner = User::factory()->create();
        $target = $this->standard('back_squat', 'Back Squat');
        $source = Exercise::factory()->create([
            'user_id' => $owner->id,
            'name' => 'My Squat',
            'canonical_name' => 'my_squat_variation',
            'log_type' => 'barbell',
        ]);

        app(ExerciseMergeService::class)->mergeExercises($source, $target, $admin);

        $this->assertSame(1, ExerciseMergeLog::query()->count());
        $row = ExerciseLibraryChange::query()->sole();
        $this->assertSame('merge', $row->op);
        $this->assertSame('back_squat', $row->canonical_name);
        $this->assertSame('back_squat', $row->into);
        $this->assertSame('back_squat', $row->before['id']);
        $this->assertSame('back_squat', $row->after['id']);
        $this->assertContains('my_squat_variation', $row->after['aliases']);
        $this->assertNotContains('my_squat_variation', $row->before['aliases']);
        $this->assertSame('admin', $row->source);
        $this->assertSame($admin->id, $row->user_id);
        $this->assertNotSame('', trim($row->reason));
    }

    #[Test]
    public function a_history_row_cannot_be_updated(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat'],
        ])])->assertExitCode(0);

        $row = ExerciseLibraryChange::query()->sole();

        $this->expectException(LogicException::class);
        $row->update(['reason' => 'rewritten']);
    }

    #[Test]
    public function a_history_row_cannot_be_deleted(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat'],
        ])])->assertExitCode(0);

        $row = ExerciseLibraryChange::query()->sole();

        try {
            $row->delete();
            $this->fail('Deleting a history row should throw.');
        } catch (LogicException) {
        }

        $this->assertSame(1, ExerciseLibraryChange::query()->count());
    }
}
