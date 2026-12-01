<?php

namespace Tests\Feature\PR;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Services\PR\PrNaturalKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #111: a read-only command lists live PR rows that share a natural key. It writes nothing, and its SQL key
 * and the PHP key agree on every row. Since #120 the key holds the slot, so a speed group is a group of
 * copies like any other.
 */
class CheckPrNaturalKeyDuplicatesTest extends TestCase
{
    use RefreshDatabase;
    use WithoutPrNaturalKeyIndex;

    private const COMMAND = 'prs:check-natural-key-duplicates';

    private User $athlete;

    private Exercise $exercise;

    private LiftLog $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropPrNaturalKeyIndex();

        $this->athlete = User::factory()->create();
        $this->exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $this->log = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->exercise->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pr(array $overrides = []): int
    {
        return DB::table('personal_records')->insertGetId(array_merge([
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->exercise->id,
            'lift_log_id' => $this->log->id,
            'pr_type' => 'rep_specific',
            'rep_count' => 5,
            'weight' => 100,
            'pr_slot' => 'reps=5',
            'unit' => 'lbs',
            'value' => 100,
            'achieved_at' => '2026-11-20 09:00:00',
            'created_at' => '2026-11-20 09:00:00',
            'updated_at' => '2026-11-20 09:00:00',
            'deleted_at' => null,
        ], $overrides));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function prRows(): array
    {
        return DB::table('personal_records')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function keyPrefix(): string
    {
        return implode('|', [$this->athlete->id, $this->exercise->id, $this->log->id]);
    }

    /**
     * The output line that holds a natural key.
     */
    private function lineFor(string $output, string $key): string
    {
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, $key.' ')) {
                return $line;
            }
        }
        $this->fail("No line for {$key} in:\n{$output}");
    }

    #[Test]
    public function the_check_lists_seeded_live_duplicates_speed_included_and_writes_nothing(): void
    {
        $density = ['pr_type' => 'density', 'rep_count' => null];
        $speed = ['pr_type' => 'speed', 'rep_count' => null, 'weight' => 220];
        $first = $this->pr();
        $second = $this->pr(['value' => 105, 'weight' => 105]);
        $densityA = $this->pr($density + ['weight' => 100, 'pr_slot' => 'load=100', 'value' => 12]);
        $densityB = $this->pr($density + ['weight' => '100.00', 'pr_slot' => 'load=100', 'value' => 14]);
        $speed40 = $this->pr($speed + ['pr_slot' => 'load=220;distance=40', 'value' => 18]);
        $speed40Copy = $this->pr($speed + ['pr_slot' => 'load=220;distance=40', 'value' => 18]);
        $this->pr($speed + ['pr_slot' => 'load=220;distance=80', 'value' => 45]);
        $this->pr(['deleted_at' => '2026-11-21 09:00:00']);
        $this->pr($density + ['weight' => 120, 'pr_slot' => 'load=120', 'value' => 9]);
        $before = $this->prRows();

        $exitCode = Artisan::call(self::COMMAND, ['--no-interaction' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('3 duplicate', $output);
        $this->assertStringContainsString("{$first}, {$second}", $this->lineFor($output, $this->keyPrefix().'|rep_specific|reps=5'));
        $this->assertStringContainsString("{$densityA}, {$densityB}", $this->lineFor($output, $this->keyPrefix().'|density|load=100'));
        $this->assertStringContainsString("{$speed40}, {$speed40Copy}", $this->lineFor($output, $this->keyPrefix().'|speed|load=220;distance=40'));

        $this->assertStringNotContainsString('distance=80', $output);
        $this->assertStringNotContainsString('load=120', $output);
        $this->assertStringNotContainsString('may be real', $output);
        $this->assertStringNotContainsStringIgnoringCase('migration', $output);
        $this->assertSame($before, $this->prRows());
    }

    #[Test]
    public function the_check_reports_no_duplicates_on_a_clean_table(): void
    {
        $this->pr();
        $this->pr(['rep_count' => 3, 'pr_slot' => 'reps=3']);
        $this->pr(['deleted_at' => '2026-11-21 09:00:00']);
        $this->pr(['deleted_at' => '2026-11-22 09:00:00']);

        $this->artisan(self::COMMAND, ['--no-interaction' => true])
            ->expectsOutputToContain('No duplicate')
            ->assertExitCode(0);
    }

    #[Test]
    public function the_command_and_the_php_key_agree_on_a_speed_row(): void
    {
        $speed = ['pr_type' => 'speed', 'rep_count' => null, 'pr_slot' => 'load=100;distance=40'];
        $kept = $this->pr($speed + ['weight' => 100, 'value' => 1.2]);
        $this->pr($speed + ['weight' => '100.0', 'value' => 1.3]);
        $expected = PrNaturalKey::forRow((array) DB::table('personal_records')->find($kept));

        Artisan::call(self::COMMAND, ['--no-interaction' => true]);

        $this->assertSame($this->keyPrefix().'|speed|load=100;distance=40', $expected);
        $this->assertStringContainsString($expected, Artisan::output());
    }
}
