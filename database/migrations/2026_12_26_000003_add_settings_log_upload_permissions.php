<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Site settings, the activity log and the uploads page were open to every
 * admin panel login (shop staff too). They need a permission now; the
 * superadmin gets them here, other roles from Permissions → Roles.
 */
return new class extends Migration
{
    private const NAMES = ['site_settings.manage', 'activity_log.view', 'upload.manage'];

    public function up(): void
    {
        // New install: PermissionSeeder makes them.
        $super = Role::where('name', 'superadmin')->first();
        if (! $super) {
            return;
        }

        foreach (self::NAMES as $name) {
            Permission::findOrCreate($name, $super->guard_name);
        }
        $super->givePermissionTo(self::NAMES);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('name', self::NAMES)->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
