<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lending_positions', function (Blueprint $table) {
            $table->string('withdrawal_tx_hash', 66)->nullable()->unique()->after('deposit_tx_hash');
        });

        Schema::table('loans', function (Blueprint $table) {
            $table->string('disbursement_status', 32)->default('pending')->after('status');
            $table->string('disbursement_reference', 128)->nullable()->after('disbursement_status');
        });

        Schema::table('collateral_positions', function (Blueprint $table) {
            $table->string('release_tx_hash', 66)->nullable()->unique()->after('deposit_tx_hash');
        });
    }

    public function down(): void
    {
        Schema::table('collateral_positions', function (Blueprint $table) {
            $table->dropColumn('release_tx_hash');
        });

        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn(['disbursement_status', 'disbursement_reference']);
        });

        Schema::table('lending_positions', function (Blueprint $table) {
            $table->dropColumn('withdrawal_tx_hash');
        });
    }
};
