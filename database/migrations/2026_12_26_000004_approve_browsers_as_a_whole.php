<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Device approval now covers the browser itself (device_approvals row without
 * a user) and superadmins are not exempt any more. So that nobody who works
 * today is locked out: browsers approved before, the superadmins' browsers of
 * the last 30 days, and the apps signed in now stay approved. The admin can
 * revoke any of them (Devices → Access Requests → Approved).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_approvals', fn (Blueprint $table) => $table->unsignedBigInteger('user_id')->nullable()->change());

        $owners = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', 'superadmin')->pluck('model_has_roles.model_id');
        $row = fn (int $device, ?int $user, string $source) => [
            'device_id' => $device, 'user_id' => $user, 'status' => 'approved', 'source' => $source, 'request_count' => 1,
            'note' => 'In use before approval was needed', 'last_requested_at' => now(), 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ];

        $browsers = DB::table('devices')->where('source', 'web')
            ->where(fn ($q) => $q
                ->whereIn('id', DB::table('device_approvals')->where('status', 'approved')->select('device_id'))
                ->orWhere(fn ($w) => $w->whereIn('user_id', $owners)->where('last_active_at', '>=', now()->subDays(30))))
            ->pluck('id');
        foreach ($browsers as $id) {
            DB::table('device_approvals')->insert($row($id, null, 'web'));
        }

        // Apps signed in by a superadmin had no approval of their own.
        $tokens = DB::table('personal_access_tokens')->whereNotNull('device_id')->whereIn('tokenable_id', $owners)->distinct()->get(['device_id', 'tokenable_id']);
        foreach ($tokens as $t) {
            if (DB::table('devices')->where('id', $t->device_id)->exists()
                && ! DB::table('device_approvals')->where('device_id', $t->device_id)->where('user_id', $t->tokenable_id)->exists()) {
                DB::table('device_approvals')->insert($row($t->device_id, $t->tokenable_id, 'app'));
            }
        }
    }

    public function down(): void
    {
        DB::table('device_approvals')->whereNull('user_id')->delete();
        Schema::table('device_approvals', fn (Blueprint $table) => $table->unsignedBigInteger('user_id')->nullable(false)->change());
    }
};
