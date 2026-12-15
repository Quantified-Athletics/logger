<?php

namespace Tests\Helpers;

use App\Models\Role;
use App\Models\User;

/**
 * Every `/prism/{gym}/…` route needs a Prism role on the user's own gym (#150). Tests of what a Prism
 * route does, rather than who may call it, sign in through these.
 */
trait GrantsPrismAccess
{
    /**
     * Make the user a `Programmer` of the gym: an editor on that gym and nowhere else.
     */
    protected function asPrismProgrammer(User $user, string $gymId): User
    {
        $user->roles()->syncWithoutDetaching([Role::firstOrCreate(['name' => 'Programmer'])->id]);
        $user->forceFill(['gym_id' => $gymId])->save();
        $user->unsetRelation('roles');

        return $user;
    }

    /**
     * Make the user a `Coach` of the gym: a viewer on that gym and nowhere else.
     */
    protected function asPrismCoach(User $user, string $gymId): User
    {
        $user->roles()->syncWithoutDetaching([Role::firstOrCreate(['name' => 'Coach'])->id]);
        $user->forceFill(['gym_id' => $gymId])->save();
        $user->unsetRelation('roles');

        return $user;
    }

    /**
     * Make the user a `Programmer` and an `Admin`: an editor on any gym, an unknown one included, so
     * the route's own answer (such as a 404) is what the test sees.
     */
    protected function asPrismProgrammerOnAnyGym(User $user): User
    {
        foreach (['Programmer', 'Admin'] as $role) {
            $user->roles()->syncWithoutDetaching([Role::firstOrCreate(['name' => $role])->id]);
        }
        $user->unsetRelation('roles');

        return $user;
    }
}
