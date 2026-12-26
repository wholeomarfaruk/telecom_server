<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** No public website any more: the customer panel at "/" is the front page. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('panels')->where('slug', 'website')->delete();
    }

    public function down(): void
    {
        DB::table('panels')->insertOrIgnore([
            'name' => 'Website', 'slug' => 'website', 'description' => 'Public website — no login required.',
            'route_name' => null, 'is_active' => true, 'sort_order' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
};
