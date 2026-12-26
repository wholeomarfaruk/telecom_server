<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $roles = [
            'superadmin',
            'admin',
            'user',
            'customer',
            'employee',   // shop staff: POS, customers, the cash drawer — not phones / SIMs / wallets / services (admin sets those up)
        ];
        foreach ($roles as $role) {
            // Role::create(['name' => $role]);
            Role::firstOrCreate(['name' => $role]);
        }

        //permissions
        $permissions = [
            //user
            ['id' => 1, 'name' => 'user.show'],
            ['id' => 2, 'name' => 'user.view'],
            ['id' => 3, 'name' => 'user.create'],
            ['id' => 4, 'name' => 'user.edit'],
            ['id' => 5, 'name' => 'user.delete'],
            ['id' => 6, 'name' => 'user.role_assign'],
            ['id' => 7, 'name' => 'user.role_remove'],

            //permissions
            ['id' => 8, 'name' => 'permission.show'],
            ['id' => 9, 'name' => 'permission.view'],
            ['id' => 10, 'name' => 'permission.create'],
            ['id' => 11, 'name' => 'permission.edit'],
            ['id' => 12, 'name' => 'permission.delete'],

            //roles
            ['id' => 13, 'name' => 'role.view'],
            ['id' => 14, 'name' => 'role.create'],
            ['id' => 15, 'name' => 'role.edit'],
            ['id' => 16, 'name' => 'role.delete'],

            //panel
            ['id' => 17, 'name' => 'panel.show'],
            ['id' => 18, 'name' => 'panel.view'],
            ['id' => 23, 'name' => 'panel.create'],
            ['id' => 24, 'name' => 'panel.edit'],
            ['id' => 25, 'name' => 'panel.delete'],

            //dashboard
            ['id' => 19, 'name' => 'dashboard.readonly'],
            ['id' => 20, 'name' => 'dashboard.view'],

            //UI components
            ['id' => 21, 'name' => 'ui.show'],
            ['id' => 22, 'name' => 'ui_components.view'],

            //advance
            ['id' => 26, 'name' => 'developer_tools.view'],
            ['id' => 27, 'name' => 'system_health.view'],
            ['id' => 28, 'name' => 'license_configuration.view'],
            ['id' => 29, 'name' => 'license_configuration.manage'],
            ['id' => 30, 'name' => 'sms_configuration.view'],
            ['id' => 31, 'name' => 'sms_configuration.manage'],
            ['id' => 32, 'name' => 'email_configuration.view'],
            ['id' => 33, 'name' => 'email_configuration.manage'],
            ['id' => 34, 'name' => 'notification_configuration.view'],
            ['id' => 35, 'name' => 'notification_configuration.manage'],

            //master profiles
            ['id' => 36, 'name' => 'profile.view'],
            ['id' => 37, 'name' => 'profile.create'],
            ['id' => 38, 'name' => 'profile.edit'],
            ['id' => 39, 'name' => 'profile.delete'],
            ['id' => 40, 'name' => 'profile.login_manage'],
            ['id' => 41, 'name' => 'profile_type.view'],
            ['id' => 42, 'name' => 'profile_type.manage'],

            //advance: media & queue
            ['id' => 43, 'name' => 'media_settings.view'],
            ['id' => 44, 'name' => 'media_settings.manage'],
            ['id' => 45, 'name' => 'queue_setup.view'],
            ['id' => 46, 'name' => 'queue_setup.manage'],

            //request monitor
            ['id' => 47, 'name' => 'request_monitor.view'],
            ['id' => 48, 'name' => 'request_monitor.manage'],

            //devices & blocks
            ['id' => 49, 'name' => 'device.view'],
            ['id' => 50, 'name' => 'device.manage'],
            ['id' => 51, 'name' => 'device_block.view'],
            ['id' => 52, 'name' => 'device_block.manage'],

            //device access approval
            ['id' => 53, 'name' => 'device_access.view'],
            ['id' => 54, 'name' => 'device_access.manage'],

            //service agents & services
            ['id' => 55, 'name' => 'agent.view'],
            ['id' => 56, 'name' => 'agent.manage'],
            ['id' => 57, 'name' => 'service.view'],
            ['id' => 58, 'name' => 'service.manage'],

            //transactions
            ['id' => 59, 'name' => 'transaction.view'],     // POS, history
            ['id' => 60, 'name' => 'transaction.manage'],   // send, settle, due paid, cancel, resolve
            ['id' => 61, 'name' => 'transaction.create'],   // add requests (customer panel / POS)

            //shops / branches and their cash drawers
            ['id' => 62, 'name' => 'shop.all'],      // owner: sees and works in every shop
            ['id' => 63, 'name' => 'shop.manage'],   // add / edit shops, their staff
            ['id' => 64, 'name' => 'cash.view'],     // the shop's cash drawer
            ['id' => 65, 'name' => 'cash.manage'],   // expenses, owner in / out, transfers, count the drawer

            //settings pages
            ['id' => 66, 'name' => 'site_settings.manage'],  // site settings, countries, genders, currencies, languages
            ['id' => 67, 'name' => 'activity_log.view'],
            ['id' => 68, 'name' => 'upload.manage'],         // the Uploads page (all files)

        ];
        foreach ($permissions as $permission) {
            // Permission::create(['name' => $permission]);
            // By name: a live database may have given it another id (a migration added it).
            Permission::firstOrCreate(['name' => $permission['name']]);
        }
      

        // Customers create requests from the customer panel.
        // Only a role nobody set up yet: seeding again keeps what the admin chose.
        $defaults = [
            'customer' => ['transaction.create'],
            'employee' => ['transaction.view', 'transaction.manage', 'transaction.create', 'cash.view', 'cash.manage'],
        ];
        foreach ($defaults as $name => $list) {
            $role = Role::findByName($name);
            if (! $role->permissions()->exists()) {
                $role->syncPermissions($list);
            }
        }
    }
}
