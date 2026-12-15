<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A separate USSD script per customer type (the service's input:
 * prepaid / postpaid / personal / agent), e.g. GP recharge prepaid vs
 * postpaid. { "postpaid": [ steps… ] } — a type without its own script
 * runs the action's usual steps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_actions', function (Blueprint $table) {
            $table->json('type_scripts')->nullable()->after('steps');
        });
    }

    public function down(): void
    {
        Schema::table('service_actions', function (Blueprint $table) {
            $table->dropColumn('type_scripts');
        });
    }
};
