<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('first_name', 80);
            $table->string('middle_name', 80)->nullable();
            $table->string('last_name', 80);
            $table->date('date_of_birth')->nullable();
            $table->string('country_code', 2)->default('NG');
            $table->string('bvn_hash')->nullable();
            $table->string('nin_hash')->nullable();
            $table->timestamps();
        });

        Schema::create('policy_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('policy_type', 48);
            $table->string('policy_version', 32);
            $table->timestamp('accepted_at');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'policy_type']);
        });

        Schema::create('kyc_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('target_tier');
            $table->string('status', 24)->default('pending')->index();
            $table->string('verification_provider', 64)->nullable();
            $table->string('provider_reference', 128)->nullable();
            $table->text('submitted_payload_encrypted')->nullable();
            $table->foreignId('reviewed_by_staff_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->text('review_notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kyc_cases');
        Schema::dropIfExists('policy_consents');
        Schema::dropIfExists('user_profiles');
    }
};
