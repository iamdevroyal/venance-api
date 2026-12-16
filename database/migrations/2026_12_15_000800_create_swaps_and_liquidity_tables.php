<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $isSqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        $baseUnitColumn = static function (Blueprint $table, string $name) use ($isSqlite) {
            return $isSqlite ? $table->string($name, 78) : $table->decimal($name, 38, 0);
        };

        Schema::create('liquidity_sources', function (Blueprint $table) use ($baseUnitColumn) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 120);
            $table->string('source_type', 32)->default('platform_inventory'); // platform_inventory | external_lp
            $table->string('asset_code', 16)->index(); // VERY | NGN
            $baseUnitColumn($table, 'available_balance_base_units')->default('0');
            $baseUnitColumn($table, 'reserved_balance_base_units')->default('0');
            $table->unsignedBigInteger('indicative_rate_kobo_per_very')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('swap_quotes', function (Blueprint $table) use ($baseUnitColumn) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('liquidity_source_id')->constrained('liquidity_sources');
            $table->string('from_asset', 16); // VERY | NGN
            $table->string('to_asset', 16); // NGN | VERY
            $table->unsignedBigInteger('rate_kobo_per_very');
            $baseUnitColumn($table, 'input_amount_base_units');
            $baseUnitColumn($table, 'gross_output_base_units');
            $baseUnitColumn($table, 'fee_base_units');
            $baseUnitColumn($table, 'net_output_base_units');
            $table->string('fee_asset', 16);
            $baseUnitColumn($table, 'reserved_amount_base_units');
            $table->string('reserved_asset', 16);
            $table->string('status', 24)->default('active')->index(); // active | executed | expired | released
            $table->timestamp('expires_at')->index();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('swap_executions', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('quote_id')->unique()->constrained('swap_quotes');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('liquidity_source_id')->constrained('liquidity_sources');
            $table->string('idempotency_key', 128)->unique();
            $table->string('destination_address', 42)->nullable();
            $table->foreignId('payout_account_id')->nullable()->constrained('user_payout_accounts');
            $table->string('status', 24)->default('settling')->index(); // pending | settling | completed | failed | reversed
            $table->string('settlement_reference', 128)->nullable();
            $table->foreignId('ledger_journal_id')->nullable()->constrained('ledger_journals');
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('swap_executions');
        Schema::dropIfExists('swap_quotes');
        Schema::dropIfExists('liquidity_sources');
    }
};
