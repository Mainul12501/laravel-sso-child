<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class RoleSeeder extends Seeder
{
    /**
     * Seed the local roles this child site manages independently of the parent.
     */
    public function run(): void
    {
        Role::findOrCreate('member');
    }
}
