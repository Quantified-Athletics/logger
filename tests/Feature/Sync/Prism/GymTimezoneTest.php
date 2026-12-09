<?php

namespace Tests\Feature\Sync\Prism;

use App\Sync\Models\Gym;
use Database\Seeders\GymSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each gym stores its IANA time zone (#172, S1).
 */
class GymTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_09_120000_add_timezone_to_gyms_table.php';

    public function test_a_new_gym_gets_the_default_zone(): void
    {
        $gym = Gym::create(['id' => 'new-gym', 'name' => 'New Gym']);

        $this->assertSame('America/Los_Angeles', $gym->timezone);
        $this->assertSame('America/Los_Angeles', $gym->fresh()->timezone);
    }

    public function test_seeded_gyms_read_the_default_zone(): void
    {
        $this->seed(GymSeeder::class);

        foreach (['flagship', 'the-cove', 'maurits'] as $id) {
            $this->assertSame('America/Los_Angeles', Gym::findOrFail($id)->timezone, $id);
        }
    }

    public function test_a_gym_keeps_a_real_zone(): void
    {
        $gym = Gym::create(['id' => 'eu-gym', 'name' => 'EU Gym', 'timezone' => 'Europe/Amsterdam']);

        $this->assertSame('Europe/Amsterdam', $gym->fresh()->timezone);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidZones(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'made up' => ['Mars/Olympus_Mons'],
            'not a string' => [42],
        ];
    }

    #[DataProvider('invalidZones')]
    public function test_a_gym_refuses_a_zone_that_is_not_real(mixed $zone): void
    {
        $this->expectException(InvalidArgumentException::class);

        Gym::create(['id' => 'bad-gym', 'name' => 'Bad Gym', 'timezone' => $zone]);
    }

    public function test_the_column_refuses_null(): void
    {
        $this->assertTrue(Schema::hasColumn('gyms', 'timezone'));
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('gyms')->where('id', 'flagship')->update(['timezone' => null]);
    }

    public function test_the_migration_sets_every_existing_gym_and_runs_down_and_up(): void
    {
        /** @var Migration $migration */
        $migration = require database_path(self::MIGRATION);

        $this->assertTrue(Schema::hasColumn('gyms', 'timezone'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('gyms', 'timezone'));

        foreach (['flagship' => 'Flagship', 'the-cove' => 'The Cove', 'maurits' => 'Maurits PT'] as $id => $name) {
            DB::table('gyms')->updateOrInsert(['id' => $id], ['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }

        $migration->up();

        $this->assertTrue(Schema::hasColumn('gyms', 'timezone'));
        $this->assertSame(
            ['flagship' => 'America/Los_Angeles', 'maurits' => 'America/Los_Angeles', 'the-cove' => 'America/Los_Angeles'],
            DB::table('gyms')->orderBy('id')->pluck('timezone', 'id')->all(),
        );
    }
}
