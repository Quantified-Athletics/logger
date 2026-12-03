<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\GymSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * S1 (#150): one migration adds the Programmer and Coach roles and `users.gym_id`, makes every user on a
 * staff domain a Programmer of that gym and every Admin a Programmer without a gym, and touches nobody
 * else. Rolling it back leaves every user with the roles they had.
 *
 * No RefreshDatabase: SQLite rebuilds `users` to add or drop the foreign key, and inside the test's
 * transaction that rebuild would cascade into `role_user`, which the migration itself never runs inside.
 * Each test migrates its own fresh in-memory database instead.
 */
class PrismRolesMigrationTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_03_120000_add_prism_roles_and_gym_to_users.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        config(['prism_access.staff_domains' => [
            'staff-one.example.test' => 'flagship',
            'staff-two.example.test' => 'the-cove',
        ]]);
    }

    #[Test]
    public function migrations_create_the_roles_and_the_column(): void
    {
        $this->assertTrue(Role::where('name', 'Programmer')->exists());
        $this->assertTrue(Role::where('name', 'Coach')->exists());
        $this->assertTrue(Schema::hasColumn('users', 'gym_id'));
    }

    #[Test]
    public function the_role_seeder_creates_the_roles_on_a_database_without_them(): void
    {
        DB::table('roles')->delete();

        $this->seed(RoleSeeder::class);

        $this->assertEqualsCanonicalizing(
            ['Admin', 'Athlete', 'Programmer', 'Coach'],
            Role::pluck('name')->all(),
        );
    }

    #[Test]
    public function the_role_seeder_runs_after_the_migration_without_a_second_row(): void
    {
        $this->seed(RoleSeeder::class);

        $this->assertSame(1, Role::where('name', 'Programmer')->count());
        $this->assertSame(1, Role::where('name', 'Coach')->count());
    }

    #[Test]
    public function up_gives_staff_and_admins_programmer_and_touches_nobody_else(): void
    {
        $users = $this->seedUsersBeforeTheMigration();

        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        $this->assertRolesAndGym($users['flagshipStaff'], ['Programmer'], 'flagship');
        $this->assertRolesAndGym($users['coveStaff'], ['Programmer'], 'the-cove');
        $this->assertRolesAndGym($users['staffAthlete'], ['Athlete', 'Programmer'], 'flagship');
        $this->assertRolesAndGym($users['upperCaseStaff'], ['Programmer'], 'the-cove');
        $this->assertRolesAndGym($users['admin'], ['Admin', 'Athlete', 'Programmer'], null);
        $this->assertRolesAndGym($users['staffAdmin'], ['Admin', 'Programmer'], 'flagship');
        $this->assertRolesAndGym($users['athlete'], ['Athlete'], null);
        $this->assertRolesAndGym($users['noRoles'], [], null);
        $this->assertRolesAndGym($users['lookalike'], ['Athlete'], null);
    }

    #[Test]
    public function up_leaves_a_staff_user_without_a_gym_when_the_gym_row_is_missing(): void
    {
        config(['prism_access.staff_domains' => ['staff-three.example.test' => 'no-such-gym']]);
        $this->rollBackTheMigration();
        $staff = $this->user('coach@staff-three.example.test', []);

        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        $this->assertRolesAndGym($staff, ['Programmer'], null);
    }

    #[Test]
    public function running_up_again_adds_no_second_role_row(): void
    {
        $users = $this->seedUsersBeforeTheMigration();
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $migration->up();
        $migration->up();

        $programmer = Role::where('name', 'Programmer')->value('id');
        $this->assertSame(1, DB::table('role_user')->where('user_id', $users['flagshipStaff'])->where('role_id', $programmer)->count());
        $this->assertSame(1, Role::where('name', 'Programmer')->count());
    }

    #[Test]
    public function down_restores_every_user_to_the_roles_they_had(): void
    {
        $users = $this->seedUsersBeforeTheMigration();
        $before = $this->rolesByUser($users);
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        $this->rollBackTheMigration();

        $this->assertSame($before, $this->rolesByUser($users));
        $this->assertFalse(Schema::hasColumn('users', 'gym_id'));
        $this->assertFalse(DB::table('roles')->whereIn('name', ['Programmer', 'Coach'])->exists());
    }

    /**
     * Rolls the migration back, seeds the gyms and every kind of user, and returns their ids by kind.
     *
     * @return array<string, int>
     */
    private function seedUsersBeforeTheMigration(): array
    {
        $this->rollBackTheMigration();
        $this->seed(GymSeeder::class);

        return [
            'flagshipStaff' => $this->user('coach@staff-one.example.test', []),
            'coveStaff' => $this->user('coach@staff-two.example.test', []),
            'staffAthlete' => $this->user('lifter@staff-one.example.test', ['Athlete']),
            'upperCaseStaff' => $this->user(' Head.Coach@STAFF-TWO.example.test ', []),
            'admin' => $this->user('owner@other.example.test', ['Admin', 'Athlete']),
            'staffAdmin' => $this->user('boss@staff-one.example.test', ['Admin']),
            'athlete' => $this->user('athlete@other.example.test', ['Athlete']),
            'noRoles' => $this->user('nobody@other.example.test', []),
            'lookalike' => $this->user('staff-one.example.test@other.example.test', ['Athlete']),
        ];
    }

    private function rollBackTheMigration(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION, '--no-interaction' => true])->assertSuccessful();
    }

    /**
     * @param  list<string>  $roles
     */
    private function user(string $email, array $roles): int
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Fixture',
            'email' => $email,
            'password' => 'not-a-real-hash',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($roles as $name) {
            $roleId = DB::table('roles')->where('name', $name)->value('id')
                ?? DB::table('roles')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('role_user')->insert(['role_id' => $roleId, 'user_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /**
     * @param  list<string>  $roles
     */
    private function assertRolesAndGym(int $userId, array $roles, ?string $gym): void
    {
        $user = User::findOrFail($userId);

        $this->assertEqualsCanonicalizing($roles, $user->roles()->pluck('name')->all(), $user->email);
        $this->assertSame($gym, $user->gym_id, $user->email);
        $this->assertSame($gym, $user->gym?->id, $user->email);
    }

    /**
     * @param  array<string, int>  $users
     * @return array<string, list<string>>
     */
    private function rolesByUser(array $users): array
    {
        return array_map(function (int $id): array {
            $names = DB::table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
                ->where('role_user.user_id', $id)->pluck('roles.name')->all();
            sort($names);

            return $names;
        }, $users);
    }
}
