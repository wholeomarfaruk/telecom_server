<?php

namespace Database\Seeders;

use App\Models\Panel;
use App\Models\ProfileType;
use Illuminate\Database\Seeder;

/**
 * Default profile types. Edit, deactivate or delete them from
 * Admin → Profiles → Profile Types; add project-specific ones
 * (Patient, Student, Tenant, Supplier…) the same way.
 *
 * Only creates missing types — re-seeding never overwrites admin changes.
 */
class ProfileTypeSeeder extends Seeder
{
    public function run(): void
    {
        $adminPanel = Panel::where('slug', 'admin')->value('id');
        $userPanel = Panel::where('slug', 'user')->value('id');

        $types = [
            [
                'name' => 'Customer',
                'plural_name' => 'Customers',
                'slug' => 'customer',
                'description' => 'People or businesses that buy from you.',
                'icon' => 'shopping-bag',
                'color' => 'indigo',
                'code_prefix' => 'CUS',
                'allow_login' => true,
                'default_role' => 'user',
                'default_panel_id' => $userPanel,
                'assign_on_registration' => true,
                'sort_order' => 1,
                'fields' => [
                    ['key' => 'customer_group', 'label' => 'Customer Group', 'type' => 'select', 'options' => ['Retail', 'Wholesale', 'VIP'], 'required' => false],
                    ['key' => 'credit_limit', 'label' => 'Credit Limit', 'type' => 'number', 'required' => false],
                ],
            ],
            [
                'name' => 'Employee',
                'plural_name' => 'Employees',
                'slug' => 'employee',
                'description' => 'Staff members working for the business.',
                'icon' => 'briefcase',
                'color' => 'emerald',
                'code_prefix' => 'EMP',
                'allow_login' => true,
                'default_role' => 'admin',
                'default_panel_id' => $adminPanel,
                'assign_on_registration' => false,
                'sort_order' => 2,
                'fields' => [
                    ['key' => 'department', 'label' => 'Department', 'type' => 'text', 'required' => false],
                    ['key' => 'joining_date', 'label' => 'Joining Date', 'type' => 'date', 'required' => false],
                    ['key' => 'employment_type', 'label' => 'Employment Type', 'type' => 'select', 'options' => ['Full-time', 'Part-time', 'Contract', 'Intern'], 'required' => false],
                    ['key' => 'salary', 'label' => 'Salary', 'type' => 'number', 'required' => false],
                ],
            ],
            [
                'name' => 'Vendor',
                'plural_name' => 'Vendors',
                'slug' => 'vendor',
                'description' => 'Suppliers and service providers you buy from.',
                'icon' => 'package',
                'color' => 'amber',
                'code_prefix' => 'VEN',
                'allow_login' => false,
                'default_role' => null,
                'default_panel_id' => null,
                'assign_on_registration' => false,
                'sort_order' => 3,
                'fields' => [
                    ['key' => 'payment_terms', 'label' => 'Payment Terms', 'type' => 'select', 'options' => ['Advance', 'On delivery', 'Net 15', 'Net 30', 'Net 60'], 'required' => false],
                    ['key' => 'bank_account', 'label' => 'Bank Account', 'type' => 'text', 'required' => false],
                ],
            ],
            [
                'name' => 'Owner',
                'plural_name' => 'Owners',
                'slug' => 'owner',
                'description' => 'Business owners, partners and shareholders.',
                'icon' => 'crown',
                'color' => 'violet',
                'code_prefix' => 'OWN',
                'allow_login' => true,
                'default_role' => 'admin',
                'default_panel_id' => $adminPanel,
                'assign_on_registration' => false,
                'sort_order' => 4,
                'fields' => [
                    ['key' => 'ownership_percentage', 'label' => 'Ownership %', 'type' => 'number', 'required' => false],
                ],
            ],
        ];

        foreach ($types as $type) {
            ProfileType::firstOrCreate(['slug' => $type['slug']], $type);
        }
    }
}
