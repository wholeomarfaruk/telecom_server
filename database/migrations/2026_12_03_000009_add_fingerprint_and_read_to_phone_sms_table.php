<?php

use App\Models\PhoneSms;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS inbox, part 2:
 *  fingerprint  hash of phone + SIM slot + sender + text + receive time — the
 *               same SMS sent twice is caught even without the phone's id
 *  read_at      unread / read in the conversation view
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_sms', function (Blueprint $table) {
            $table->char('fingerprint', 64)->nullable()->unique()->after('app_sms_id');
            $table->timestamp('read_at')->nullable()->after('received_at');
            $table->index(['agent_device_id', 'slot', 'sender', 'received_at'], 'phone_sms_conversation_idx');
            $table->index('read_at');
        });

        // Rows stored before this migration.
        PhoneSms::query()->each(function (PhoneSms $sms) {
            $sms->forceFill(['fingerprint' => PhoneSms::fingerprint($sms->agent_device_id, $sms->slot, $sms->sender, $sms->body, $sms->received_at)])->saveQuietly();
        });
    }

    public function down(): void
    {
        Schema::table('phone_sms', function (Blueprint $table) {
            $table->dropIndex('phone_sms_conversation_idx');
            $table->dropIndex(['read_at']);
            $table->dropUnique(['fingerprint']);
            $table->dropColumn(['fingerprint', 'read_at']);
        });
    }
};
