<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class PanelSeeder extends Seeder
{
    public function run(): void
    {
        $panels = [
            [
                'id'          => 1,
                'name'        => 'Admin Panel',
                'slug'        => 'admin',
                'description' => 'Full access to the admin dashboard and management tools.',
                'route_name'  => 'admin.dashboard',
                'is_active'   => true,
                'sort_order'  => 1,
            ],
            [
                'id'          => 2,
                'name'        => 'User Panel',
                'slug'        => 'user',
                'description' => 'Personal dashboard for registered users.',
                'route_name'  => 'dashboard',
                'is_active'   => true,
                'sort_order'  => 2,
            ],
            [
                'id'          => 4,
                'name'        => 'Customer Panel',
                'slug'        => 'customer',
                'description' => 'Customers place recharge / cash in / bill requests.',
                'route_name'  => 'customer.home',
                'is_active'   => true,
                'sort_order'  => 4,
            ],
        ];

        foreach ($panels as $panel) {
            \App\Models\Panel::firstOrCreate(['slug' => $panel['slug']], $panel);   // the admin's own name / on-off stays
        }
    }
}
