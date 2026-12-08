<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /**
     * Users who logged in but never opened their dashboard were never given a role - make them Pilots.
     */
    public function up(): void
    {
        $pilot = Role::where('name', 'Pilot')->first();

        if ($pilot === null) {
            return;
        }

        $hasRole = DB::table('model_has_roles')->where('model_type', 'App\\Models\\User')->select('model_id');

        DB::table('model_has_roles')->insert(DB::table('users')->whereNotIn('id', $hasRole)->pluck('id')
            ->map(fn ($id) => ['role_id' => $pilot->id, 'model_type' => 'App\\Models\\User', 'model_id' => $id])->all());

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Nothing to undo - Pilot is the default role
    }
};
