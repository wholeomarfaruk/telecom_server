<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master Profile System.
 *
 *  profile_types             — admin-defined kinds of profile (Customer, Employee, Vendor, Patient…)
 *  profiles                  — one master record per real person / organization
 *  profile_type_assignments  — which types a profile holds (+ per-type code & custom-field values)
 *
 * A profile may or may not have a login: `profiles.user_id` is nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profile_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');                         // Singular: "Customer"
            $table->string('plural_name')->nullable();      // "Customers" (falls back to Str::plural)
            $table->string('slug')->unique();               // "customer" — stable key used in code
            $table->string('description')->nullable();
            $table->string('icon', 40)->default('user');
            $table->string('color', 20)->default('indigo');

            // Code numbering: CUS-00001
            $table->string('code_prefix', 10);
            $table->unsignedTinyInteger('code_padding')->default(5);
            $table->unsignedBigInteger('next_number')->default(1);

            // Login behaviour
            $table->boolean('allow_login')->default(false);
            $table->string('default_role')->nullable();     // Spatie role name
            $table->foreignId('default_panel_id')->nullable()->constrained('panels')->nullOnDelete();
            $table->boolean('assign_on_registration')->default(false);

            // Custom field schema: [{key,label,type,options,required,placeholder}]
            $table->json('fields')->nullable();

            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();

            $table->string('kind', 20)->default('individual'); // individual | organization
            $table->string('display_name');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('company_name')->nullable();
            $table->string('designation')->nullable();

            // Contact
            $table->string('email')->nullable()->index();
            $table->string('country_code', 10)->nullable();
            $table->string('phone', 30)->nullable()->index();
            $table->string('alt_phone', 30)->nullable();
            $table->string('website')->nullable();

            // Personal / legal
            $table->string('gender')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('identity_number')->nullable();   // NID / passport / SSN
            $table->string('tax_number')->nullable();        // VAT / TIN / BIN

            // Address
            $table->string('address_line_1')->nullable();
            $table->string('address_line_2')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->string('country', 3)->nullable();        // countries.code

            $table->unsignedBigInteger('avatar_id')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('active')->index();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('profile_type_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('profiles')->cascadeOnDelete();
            $table->foreignId('profile_type_id')->constrained('profile_types')->cascadeOnDelete();
            $table->string('code')->unique();
            $table->json('meta')->nullable();               // custom field values for this type
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['profile_id', 'profile_type_id']);
            $table->index(['profile_type_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_type_assignments');
        Schema::dropIfExists('profiles');
        Schema::dropIfExists('profile_types');
    }
};
