<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    /**
     * Run the database seeds. Programmer and Coach are also created by a migration (#150), so every
     * role is created only when missing.
     */
    public function run(): void
    {
        foreach (['Admin', 'Athlete', 'Programmer', 'Coach'] as $name) {
            Role::firstOrCreate(['name' => $name]);
        }
    }
}
