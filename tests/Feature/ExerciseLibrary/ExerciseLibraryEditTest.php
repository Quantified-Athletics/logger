<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\Models\Exercise;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * L2 step 3 (#53): `POST /api/sync/library/ops` applies ops from the configured editors
 * (`exercise_library.editors`) only, all or nothing, and raises the library version.
 */
class ExerciseLibraryEditTest extends TestCase
{
    use RefreshDatabase;

    private function standard(string $canonicalName, string $name, string $logType = 'barbell'): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => $canonicalName,
            'name' => $name,
            'log_type' => $logType,
            'user_id' => null,
        ]);
    }

    private function actingAsEditor(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$user->email]]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function actingAsNonEditor(): User
    {
        $editor = User::factory()->create();
        config(['exercise_library.editors' => [$editor->email]]);

        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function nameOf(string $canonicalName): string
    {
        return Exercise::query()->global()->where('canonical_name', $canonicalName)->firstOrFail()->name;
    }

    #[Test]
    public function an_editors_ops_apply_and_raise_the_library_version(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->standard('strict_pull_up', 'Strict Pull-Up', 'bodyweight');
        $this->standard('pull_up', 'Pull-Up', 'bodyweight');
        $editor = $this->actingAsEditor();
        $this->assertSame(0, ExerciseLibraryChange::currentVersion());

        $response = $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [
                ['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Barbell Back Squat'], 'reason' => 'clearer name'],
                ['op' => 'merge', 'id' => 'pull_up', 'into' => 'strict_pull_up', 'reason' => 'one pull-up'],
            ],
        ]);

        $version = ExerciseLibraryChange::currentVersion();
        $this->assertSame(2, $version);
        $response->assertOk()->assertExactJson(['version' => $version, 'applied' => 2]);

        $this->assertSame('Barbell Back Squat', $this->nameOf('back_squat'));
        $this->assertNull(Exercise::query()->global()->where('canonical_name', 'pull_up')->first());

        $rows = ExerciseLibraryChange::query()->orderBy('id')->get();
        $this->assertSame(['update', 'merge'], $rows->pluck('op')->all());
        $this->assertSame(['prism'], $rows->pluck('source')->unique()->values()->all());
        $this->assertSame([$editor->id], $rows->pluck('user_id')->unique()->values()->all());
    }

    #[Test]
    public function an_athlete_source_is_recorded_as_athlete(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->actingAsEditor();

        $this->postJson('/api/sync/library/ops', [
            'source' => 'athlete',
            'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter']],
        ])->assertOk();

        $this->assertSame('athlete', ExerciseLibraryChange::query()->sole()->source);
    }

    #[Test]
    public function an_editor_address_matches_whatever_its_case(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $user = User::factory()->create(['email' => 'Editor@Example.test']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => ['editor@example.test']]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter']],
        ])->assertOk();

        $this->assertSame('Squat', $this->nameOf('back_squat'));
    }

    #[Test]
    public function a_non_editor_gets_403_and_nothing_changes(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->actingAsNonEditor();

        $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter']],
        ])->assertForbidden();

        $this->assertSame('Back Squat', $this->nameOf('back_squat'));
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function nobody_is_an_editor_while_the_list_is_empty(): void
    {
        $this->standard('back_squat', 'Back Squat');
        config(['exercise_library.editors' => []]);
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter']],
        ])->assertForbidden();

        $this->assertSame('Back Squat', $this->nameOf('back_squat'));
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function the_editors_config_reads_a_comma_separated_list(): void
    {
        $key = 'EXERCISE_LIBRARY_EDITORS';
        $value = ' one@example.test, ,Two@example.test ';
        $previousPutenv = getenv($key, true);
        $hadEnv = array_key_exists($key, $_ENV);
        $previousEnv = $_ENV[$key] ?? null;
        $hadServer = array_key_exists($key, $_SERVER);
        $previousServer = $_SERVER[$key] ?? null;

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;

        try {
            $editors = (require config_path('exercise_library.php'))['editors'];
        } finally {
            putenv($previousPutenv === false ? $key : "{$key}={$previousPutenv}");

            if ($hadEnv) {
                $_ENV[$key] = $previousEnv;
            } else {
                unset($_ENV[$key]);
            }

            if ($hadServer) {
                $_SERVER[$key] = $previousServer;
            } else {
                unset($_SERVER[$key]);
            }
        }

        $this->assertSame(['one@example.test', 'two@example.test'], $editors);
    }

    #[Test]
    public function an_op_without_a_reason_gets_422_and_nothing_changes(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->standard('strict_pull_up', 'Strict Pull-Up', 'bodyweight');
        $this->actingAsEditor();

        $response = $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [
                ['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter'],
                ['op' => 'update', 'id' => 'strict_pull_up', 'set' => ['name' => 'Pull-Up'], 'reason' => ''],
            ],
        ]);

        $response->assertUnprocessable();
        $refused = $response->json('refused');
        $this->assertCount(1, $refused);
        $this->assertSame(1, $refused[0]['index']);
        $this->assertStringContainsString('has no reason', $refused[0]['reason']);

        $this->assertSame('Back Squat', $this->nameOf('back_squat'));
        $this->assertSame('Strict Pull-Up', $this->nameOf('strict_pull_up'));
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function every_refused_op_is_listed_with_its_index(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->actingAsEditor();

        $response = $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [
                ['op' => 'update', 'id' => 'missing_lift', 'set' => ['name' => 'Missing'], 'reason' => 'typo'],
                ['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter'],
                ['op' => 'rename', 'id' => 'back_squat', 'reason' => 'no such op'],
            ],
        ])->assertUnprocessable();

        $this->assertSame([0, 2], array_column($response->json('refused'), 'index'));
        $this->assertSame('Back Squat', $this->nameOf('back_squat'));
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function an_empty_string_is_refused_as_the_command_refuses_it_and_removes_nothing(): void
    {
        $this->standard('back_squat', 'Back Squat')->update(['video' => 'squat.mp4']);
        $this->actingAsEditor();

        $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['video' => ''], 'reason' => 'blank field']],
        ])->assertUnprocessable()->assertJsonPath('refused.0.index', 0);

        $this->assertSame('squat.mp4', Exercise::query()->global()->where('canonical_name', 'back_squat')->value('video'));
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_null_in_set_removes_the_field(): void
    {
        $this->standard('back_squat', 'Back Squat')->update(['video' => 'squat.mp4']);
        $this->actingAsEditor();

        $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['video' => null], 'reason' => 'no video']],
        ])->assertOk();

        $this->assertNull(Exercise::query()->global()->where('canonical_name', 'back_squat')->value('video'));
    }

    #[Test]
    public function a_source_other_than_prism_or_athlete_gets_422_and_nothing_changes(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->actingAsEditor();

        foreach (['command', 'migration', 'admin', null] as $source) {
            $this->postJson('/api/sync/library/ops', [
                'source' => $source,
                'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter']],
            ])->assertUnprocessable();
        }

        $this->assertSame('Back Squat', $this->nameOf('back_squat'));
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_body_without_an_ops_list_gets_422(): void
    {
        $this->actingAsEditor();

        $this->postJson('/api/sync/library/ops', ['source' => 'prism'])->assertUnprocessable();
        $this->postJson('/api/sync/library/ops', ['source' => 'prism', 'ops' => 'nope'])->assertUnprocessable();

        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function an_unauthenticated_call_gets_401(): void
    {
        $this->postJson('/api/sync/library/ops', ['source' => 'prism', 'ops' => []])->assertUnauthorized();
    }
}
