<?php

namespace Database\Seeders;

use App\Models\Users\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Clear all Tables before Seeding - Thus allowing the seeder to work as intended
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        DB::table('role_has_permissions')->truncate();
        DB::table('roles')->truncate();
        DB::table('permissions')->truncate();

        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        ### Create the assignable roles
        $leadDeveloper = Role::create(['id' => 1, 'name' => 'Lead Developer']);
        $maintainer = Role::create(['id' => 2, 'name' => 'Maintainer']);
        $contributor = Role::create(['id' => 3, 'name' => 'Contributor']);
        $developer = Role::create(['id' => 4, 'name' => 'Developer']);
        $member = Role::create(['id' => 99, 'name' => 'VATSIM Member']);

        ### Create permissions...
        // System
        Permission::create(['name' => 'edit settings']);

        // Users
        Permission::create(['name' => 'view users']);
        Permission::create(['name' => 'view user data']);
        Permission::create(['name' => 'edit user data']);
        Permission::create(['name' => 'delete users']);

        // Airport & Aircraft Data
        Permission::create(['name' => 'approve changes']);
        Permission::create(['name' => 'update status']);
        Permission::create(['name' => 'view data']);
        Permission::create(['name' => 'import airports']);
        Permission::create(['name' => 'delete airports']);
        Permission::create(['name' => 'review applications']);
        Permission::create(['name' => 'view feedback']);
        Permission::create(['name' => 'view assignment logs']);
        Permission::create(['name' => 'view page access']);

        // News
        Permission::create(['name' => 'manage news']);

        // Notifications
        Permission::create(['name' => 'send notifications']);


        $leadDeveloper->syncPermissions([
            'edit settings',

            'view users',
            'view user data',
            'edit user data',
            'delete users',

            'approve changes',
            'update status',
            'view data',
            'import airports',
            'delete airports',
            'review applications',
            'view feedback',
            'view assignment logs',
            'view page access',

            'manage news',
            'send notifications'
        ]);

        $developer->syncPermissions([
            'view users',

            'import airports',
            'view feedback',
            'view assignment logs',
            'view page access',

            'manage news',
            'send notifications'
        ]);

        $maintainer->syncPermissions([
            'approve changes',
            'update status',
            'view data',
            'review applications',
        ]);
        $contributor->syncPermissions([
            'view data'
        ]);
        $member->syncPermissions([]);
    }
}
