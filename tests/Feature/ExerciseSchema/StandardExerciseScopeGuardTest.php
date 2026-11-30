<?php

namespace Tests\Feature\ExerciseSchema;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M1 S1 (#74): a standard exercise is a row with neither `user_id` nor `gym_id`, and only
 * `Exercise::scopeStandard` says so. App code that asks for standard rows with a raw
 * `whereNull('user_id')` would take every gym's rows with them, so this test refuses it everywhere
 * outside the model. A standard alias (`exercise_aliases.user_id` null) is another table and stays, and
 * a file that never names an exercise class queries some other table.
 */
class StandardExerciseScopeGuardTest extends TestCase
{
    private const MODEL = 'app/Models/Exercise.php';

    private const RAW_NULL_USER = '/whereNull\(\s*[\'"](exercises\.)?user_id[\'"]\s*\)|user_id\s+IS\s+NULL/i';

    private const EXERCISE_NULL_USER = '/\$\w*(exercise|aliased)\w*->user_id\s*===?\s*null|null\s*===?\s*\$\w*(exercise|aliased)\w*->user_id/i';

    #[Test]
    public function no_app_code_outside_the_model_asks_for_standard_exercises_with_a_raw_null_user(): void
    {
        $offences = [];

        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            if ($relative === self::MODEL) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            if (! str_contains($source, 'Exercise')) {
                continue;
            }

            foreach ($this->offencesIn($source) as $lineNumber => $line) {
                $offences[] = "{$relative}:{$lineNumber}: {$line}";
            }
        }

        $this->assertSame([], $offences, "Standard exercises asked for without Exercise::scopeStandard:\n".implode("\n", $offences));
    }

    #[Test]
    public function the_guard_catches_a_raw_exercise_query_and_lets_an_alias_query_through(): void
    {
        $controller = <<<'PHP'
            <?php
            class SomeController
            {
                public function index()
                {
                    $aliases = ExerciseAlias::query()
                        ->whereNull('user_id')
                        ->get();
                    $exercises = Exercise::query()
                        ->whereNull('user_id')
                        ->get();
                    $mixed = ExerciseAlias::query()
                        ->whereHas('exercise', fn ($query) => $query->whereNull('user_id'))
                        ->get();
                    $other = Exercise::where(function ($q) use ($id) {
                        $q->whereNull('exercises.user_id')
                          ->orWhere('user_id', $id);
                    })->get();

                    return $exercise->user_id === null;
                }
            }
            PHP;

        $this->assertSame([10, 13, 16, 20], array_keys($this->offencesIn($controller)));
    }

    /**
     * Each line that asks for exercises with a null `user_id`, keyed by its line number. A line inside
     * a statement about aliases is an alias query, unless the line itself reaches into the exercise.
     *
     * @return array<int, string>
     */
    private function offencesIn(string $source): array
    {
        $lines = preg_split('/\R/', $source);
        $offences = [];

        foreach ($lines as $index => $line) {
            if (preg_match(self::EXERCISE_NULL_USER, $line)) {
                $offences[$index + 1] = trim($line);

                continue;
            }

            if (! preg_match(self::RAW_NULL_USER, $line)) {
                continue;
            }

            if (str_contains($line, "'exercise'") || ! preg_match('/alias/i', $this->statementUpTo($lines, $index))) {
                $offences[$index + 1] = trim($line);
            }
        }

        return $offences;
    }

    /**
     * The statement the line belongs to: the lines since the last one that ended a statement or opened
     * a block, through this one.
     *
     * @param  list<string>  $lines
     */
    private function statementUpTo(array $lines, int $index): string
    {
        $start = $index;
        while ($start > 0 && ! preg_match('/[;{]\s*$/', rtrim($lines[$start - 1]))) {
            $start--;
        }

        return implode("\n", array_slice($lines, $start, $index - $start + 1));
    }
}
