<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #150: adds the Programmer and Coach roles and `users.gym_id`, then moves today's staff over. Every user
 * on a staff domain (`prism_access.staff_domains`) gets Programmer and that gym; every Admin gets
 * Programmer and keeps no gym. Nobody else is touched, and no role is ever removed. The domain match is
 * inlined, not asked of `App\Sync\StaffDomainGyms`, so this still runs if that class goes. A gym id with
 * no `gyms` row leaves the user without a gym rather than failing the deploy. Safe to run twice.
 *
 * `down()` drops the column and the two roles with their `role_user` rows.
 */
return new class extends Migration
{
    private const NEW_ROLES = ['Programmer', 'Coach'];

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'gym_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('gym_id')->nullable();
                $table->foreign('gym_id')->references('id')->on('gyms')->nullOnDelete();
            });
        }

        foreach (self::NEW_ROLES as $name) {
            if (! DB::table('roles')->where('name', $name)->exists()) {
                DB::table('roles')->insert(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $programmerId = DB::table('roles')->where('name', 'Programmer')->value('id');
        $adminIds = DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('roles.name', 'Admin')
            ->pluck('role_user.user_id')
            ->all();
        $staffGyms = $this->staffGyms();
        $knownGyms = DB::table('gyms')->pluck('id')->all();

        DB::table('users')->select(['id', 'email', 'gym_id'])->orderBy('id')->each(
            function (object $user) use ($programmerId, $adminIds, $staffGyms, $knownGyms): void {
                $gym = $staffGyms[$this->domainOf($user->email)] ?? null;
                $isAdmin = in_array($user->id, $adminIds);
                if ($gym === null && ! $isAdmin) {
                    return;
                }

                $this->grant((int) $user->id, (int) $programmerId);

                if ($gym !== null && $user->gym_id === null && in_array($gym, $knownGyms, true)) {
                    DB::table('users')->where('id', $user->id)->update(['gym_id' => $gym]);
                }
            }
        );
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'gym_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropForeign(['gym_id']);
                $table->dropColumn('gym_id');
            });
        }

        $roleIds = DB::table('roles')->whereIn('name', self::NEW_ROLES)->pluck('id')->all();
        DB::table('role_user')->whereIn('role_id', $roleIds)->delete();
        DB::table('roles')->whereIn('id', $roleIds)->delete();
    }

    /**
     * @return array<string, string>
     */
    private function staffGyms(): array
    {
        $gyms = [];
        foreach ((array) config('prism_access.staff_domains', []) as $domain => $gym) {
            if (is_string($domain) && trim($domain) !== '' && is_string($gym) && $gym !== '') {
                $gyms[strtolower(trim($domain))] = $gym;
            }
        }

        return $gyms;
    }

    private function domainOf(?string $email): string
    {
        $address = strtolower(trim((string) $email));
        $at = strrpos($address, '@');

        return $at === false || $at === 0 ? '' : substr($address, $at + 1);
    }

    private function grant(int $userId, int $roleId): void
    {
        $exists = DB::table('role_user')->where('user_id', $userId)->where('role_id', $roleId)->exists();
        if (! $exists) {
            DB::table('role_user')->insert([
                'role_id' => $roleId,
                'user_id' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};
