<?php

namespace App\Sync\Actions;

use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\StaffDomainGyms;

/**
 * On a successful Google or Apple sync sign-in (#150, #152): a user on a staff domain who has neither
 * `Programmer` nor `Coach` becomes a `Coach` of that domain's gym. It never removes or changes a role the user has,
 * and never touches a user on another domain. The user's roles are reloaded, so capabilities built
 * from the same model show the grant at once.
 */
class GrantStaffCoachRoleAction
{
    public function execute(User $user): void
    {
        $gymId = StaffDomainGyms::gymFor($user->email);
        if ($gymId === null) {
            return;
        }

        if ($user->roles()->whereIn('name', ['Programmer', 'Coach'])->exists()) {
            return;
        }

        $user->roles()->syncWithoutDetaching([Role::query()->firstOrCreate(['name' => 'Coach'])->id]);

        if ($user->gym_id === null && Gym::query()->whereKey($gymId)->exists()) {
            $user->forceFill(['gym_id' => $gymId])->save();
        }

        $user->unsetRelation('roles');
        $user->unsetRelation('gym');
    }
}
