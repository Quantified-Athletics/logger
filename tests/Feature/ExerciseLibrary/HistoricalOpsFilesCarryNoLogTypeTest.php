<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #134: the two historical ops files the 2026-11-28 data migrations apply set no `logType`, so they apply
 * under Cue 3.0 through `exercise-library:apply` too, which refuses an op that sets it (#132). The
 * fixture seeds the standard rows the way `AddEveryCanonicalRecordMigrationTest` does: one per id the
 * canonical file updates or merges.
 */
class HistoricalOpsFilesCarryNoLogTypeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * In the order their migrations run.
     */
    private const FILES_IN_MIGRATION_ORDER = [
        'database/data/exercise-library/2026-12-canonical.json',
        'database/data/exercise-library/2026-12-library-all.json',
    ];

    /**
     * @return list<array<string, mixed>>
     */
    private function opsIn(string $file): array
    {
        $document = json_decode((string) file_get_contents(base_path($file)), true, flags: JSON_THROW_ON_ERROR);

        return $document['ops'];
    }

    private function seedStandardRows(): void
    {
        foreach ($this->opsIn(self::FILES_IN_MIGRATION_ORDER[0]) as $op) {
            if ($op['op'] === 'add') {
                continue;
            }
            Exercise::factory()->create([
                'canonical_name' => $op['id'],
                'name' => $op['id'],
                'log_type' => 'barbell',
                'user_id' => null,
            ]);
        }

        $user = User::factory()->create();
        Exercise::factory()->create(['user_id' => $user->id, 'canonical_name' => 'my_own_lift', 'name' => 'My Own Lift']);
    }

    #[Test]
    public function neither_file_sets_log_type(): void
    {
        foreach (self::FILES_IN_MIGRATION_ORDER as $file) {
            foreach ($this->opsIn($file) as $index => $op) {
                $this->assertArrayNotHasKey('logType', $op['set'] ?? [], "{$file} op {$index} ({$op['id']}) sets logType.");
            }
        }
    }

    #[Test]
    public function both_files_apply_in_migration_order_onto_the_standard_rows(): void
    {
        $this->seedStandardRows();

        foreach (self::FILES_IN_MIGRATION_ORDER as $file) {
            $exitCode = Artisan::call('exercise-library:apply', ['--ops' => $file, '--no-interaction' => true]);

            $this->assertSame(0, $exitCode, "{$file} did not apply: ".Artisan::output());
        }

        $this->assertSame(721, Exercise::query()->whereNull('user_id')->count());
    }
}
