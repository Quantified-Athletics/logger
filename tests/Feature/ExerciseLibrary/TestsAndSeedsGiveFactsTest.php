<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Models\Exercise;
use Database\Seeders\GlobalExercisesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #141 S5: tests and seeds give an exercise facts, never a stored `log_type`. The factory turns a
 * `log_type` it is handed into the facts that resolve to it (`FactoryFactsForLogType`), its default is barbell
 * facts, and the global seeder writes facts. Nothing in `tests/` or `database/` creates an exercise
 * with a raw `log_type`.
 */
class TestsAndSeedsGiveFactsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_model_neither_fills_nor_casts_log_type(): void
    {
        $exercise = new Exercise;

        $this->assertNotContains('log_type', $exercise->getFillable());
        $this->assertArrayNotHasKey('log_type', $exercise->getCasts());
    }

    #[Test]
    public function the_factory_default_is_barbell_facts(): void
    {
        $exercise = Exercise::factory()->create();

        $this->assertSame(['barbell'], $exercise->equipment);
        $this->assertNull($this->storedLogType($exercise));
        $this->assertSame('barbell', $exercise->fresh()->log_type);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function logTypes(): array
    {
        return [
            'barbell' => ['barbell'],
            'bodyweight' => ['bodyweight'],
            'banded' => ['banded'],
            'static hold' => ['static-hold'],
            'cardio' => ['cardio'],
            'two-kettlebell carry' => ['weighted-carry-2-kb'],
        ];
    }

    #[Test]
    #[DataProvider('logTypes')]
    public function a_log_type_handed_to_the_factory_becomes_facts(string $logType): void
    {
        $exercise = Exercise::factory()->create(['log_type' => $logType]);

        $this->assertNull($this->storedLogType($exercise));
        $this->assertSame($logType, $exercise->log_type);
        $this->assertSame($logType, $exercise->fresh()->log_type);
    }

    #[Test]
    public function a_made_exercise_holds_no_raw_log_type(): void
    {
        $exercise = Exercise::factory()->make(['log_type' => 'banded']);

        $this->assertArrayNotHasKey('log_type', $exercise->getAttributes());
        $this->assertSame(['band'], $exercise->equipment);
        $this->assertSame('banded', $exercise->log_type);
    }

    #[Test]
    public function the_global_seeder_writes_facts(): void
    {
        $this->seed(GlobalExercisesSeeder::class);

        $exercises = Exercise::query()->whereNull('user_id')->whereNull('gym_id')->get()->keyBy('canonical_name');

        $this->assertGreaterThan(30, $exercises->count());
        foreach ($exercises as $exercise) {
            $this->assertNull($this->storedLogType($exercise), "{$exercise->canonical_name} stores a log_type.");
        }

        $this->assertSame('bodyweight-reps', $exercises['push_up']->log_type);
        $this->assertSame('barbell', $exercises['bench_press']->log_type);
        $this->assertSame(['barbell'], $exercises['bench_press']->equipment);
        $this->assertSame(1, $exercises->filter(fn (Exercise $exercise): bool => $exercise->log_type === 'banded')->count());
        $this->assertSame(1, $exercises->filter(fn (Exercise $exercise): bool => $exercise->log_type === 'weighted-carry-2-kb')->count());
        $this->assertSame(2, $exercises->filter(fn (Exercise $exercise): bool => $exercise->log_type === 'weighted-carry-1-db')->count());
    }

    #[Test]
    public function nothing_in_tests_or_database_creates_an_exercise_with_a_raw_log_type(): void
    {
        $creators = [];
        foreach ([base_path('tests'), base_path('database')] as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php' || $file->getRealPath() === __FILE__) {
                    continue;
                }

                foreach ($this->rawLogTypeCreatesIn(File::get($file->getRealPath())) as $line) {
                    $creators[] = str_replace(base_path().'/', '', $file->getRealPath()).':'.$line;
                }
            }
        }

        $this->assertSame([], $creators, 'These create an exercise with a raw log_type; give it facts or use the factory.');
    }

    /**
     * The line of each `Exercise::create(...)`, `firstOrCreate`, `updateOrCreate`, `forceCreate`,
     * `firstOrNew` or `new Exercise(...)` whose arguments carry a `log_type` key.
     *
     * @return list<int>
     */
    private function rawLogTypeCreatesIn(string $source): array
    {
        $pattern = '/(?<![\w\\\\>$])(?:\\\\?App\\\\Models\\\\)?Exercise(?:::query\(\)->|::)(?:create|forceCreate|firstOrCreate|updateOrCreate|firstOrNew)\s*\(|new\s+(?:\\\\?App\\\\Models\\\\)?Exercise\s*\(/';
        if (! preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $lines = [];
        foreach ($matches[0] as [$call, $offset]) {
            $position = $offset + strlen($call);
            $depth = 1;
            $length = strlen($source);
            while ($position < $length && $depth > 0) {
                $character = $source[$position];
                if ($character === '(') {
                    $depth++;
                } elseif ($character === ')') {
                    $depth--;
                }
                $position++;
            }

            $arguments = substr($source, $offset + strlen($call), $position - $offset - strlen($call));
            if (preg_match("/['\"]log_type['\"]\s*=>/", $arguments)) {
                $lines[] = substr_count(substr($source, 0, $offset), "\n") + 1;
            }
        }

        return $lines;
    }

    private function storedLogType(Exercise $exercise): mixed
    {
        return Exercise::withTrashed()->whereKey($exercise->id)->toBase()->first()?->log_type ?? null;
    }
}
