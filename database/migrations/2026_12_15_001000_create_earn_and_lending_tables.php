<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $isSqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        $weiColumn = static function (Blueprint $table, string $name) use ($isSqlite) {
            return $isSqlite ? $table->string($name, 78) : $table->decimal($name, 38, 0);
        };

        Schema::create('lending_pools', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 160);
            $table->string('asset_code', 16)->default('VERY');
            $table->string('pool_wallet_address', 42); // Strictly segregated from P2P ESCROW_SHARED_ADDRESS
            $table->string('product_terms_version', 32);
            $table->text('risk_disclosure_summary');
            $table->string('yield_model', 32)->default('utilization_variable');
            $table->unsignedInteger('base_apr_bps')->default(400);
            $table->unsignedInteger('utilization_multiplier_bps')->default(1200);
            $table->unsignedInteger('platform_fee_bps')->default(1000);
            $weiColumn($table, 'capacity_wei');
            $weiColumn($table, 'total_supplied_wei')->default('0');
            $weiColumn($table, 'total_borrowed_wei')->default('0');
            $weiColumn($table, 'accrued_yield_wei')->default('0');
            $weiColumn($table, 'min_deposit_wei');
            $table->unsignedInteger('max_user_concentration_bps')->default(2500);
            $table->unsignedInteger('lockup_days')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('lending_positions', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('pool_id')->constrained('lending_pools');
            $table->string('sender_linked_address', 42);
            $weiColumn($table, 'base_very_amount_wei');
            $weiColumn($table, 'unique_suffix_wei');
            $weiColumn($table, 'expected_deposit_wei');
            $table->string('open_expected_deposit_lock', 78)->nullable()->unique();
            $table->string('deposit_tx_hash', 66)->nullable()->unique();
            $weiColumn($table, 'principal_wei')->default('0');
            $weiColumn($table, 'accrued_yield_wei')->default('0');
            $weiColumn($table, 'withdrawn_wei')->default('0');
            $table->string('status', 24)->default('awaiting_deposit')->index(); // awaiting_deposit | active | withdrawal_queued | withdrawn | cancelled
            $table->string('terms_version', 32);
            $table->timestamp('consent_accepted_at');
            $table->timestamp('unlocks_at')->nullable();
            $table->timestamp('deposit_deadline_at')->index();
            $table->timestamp('funded_at')->nullable();
            $table->timestamp('withdrawal_requested_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('deposit_journal_id')->nullable()->constrained('ledger_journals');
            $table->foreignId('withdrawal_journal_id')->nullable()->constrained('ledger_journals');
            $table->timestamps();
        });

        Schema::create('loans', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('payout_account_id')->constrained('user_payout_accounts');
            $table->string('loan_currency', 16)->default('NGN');
            $table->unsignedBigInteger('principal_ngn_kobo');
            $table->unsignedBigInteger('fee_ngn_kobo')->default(0);
            $table->unsignedBigInteger('interest_accrued_ngn_kobo')->default(0);
            $table->unsignedBigInteger('repaid_ngn_kobo')->default(0);
            $table->unsignedInteger('interest_apr_bps');
            $table->unsignedInteger('term_days');
            $table->unsignedInteger('initial_ltv_bps');
            $table->unsignedInteger('margin_call_ltv_bps');
            $table->unsignedInteger('liquidation_ltv_bps');
            $table->unsignedInteger('current_ltv_bps');
            $table->unsignedBigInteger('valuation_rate_kobo_per_very');
            $table->timestamp('last_valuated_at');
            $table->string('status', 24)->default('awaiting_collateral')->index(); // awaiting_collateral | active | margin_call | liquidating | repaid | liquidated | defaulted | cancelled
            $table->string('terms_version', 32)->default('2026.12.1');
            $table->timestamp('consent_accepted_at');
            $table->timestamp('disbursed_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('cure_deadline_at')->nullable();
            $table->timestamp('repaid_at')->nullable();
            $table->foreignId('disbursement_journal_id')->nullable()->constrained('ledger_journals');
            $table->timestamps();
        });

        Schema::create('collateral_positions', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('loan_id')->unique()->constrained('loans');
            $table->foreignId('user_id')->constrained('users');
            $table->string('vault_address', 42); // Strictly segregated from P2P ESCROW_SHARED_ADDRESS
            $table->string('sender_linked_address', 42);
            $weiColumn($table, 'base_very_amount_wei');
            $weiColumn($table, 'unique_suffix_wei');
            $weiColumn($table, 'expected_deposit_wei');
            $table->string('open_expected_deposit_lock', 78)->nullable()->unique();
            $table->string('deposit_tx_hash', 66)->nullable()->unique();
            $weiColumn($table, 'locked_very_wei')->default('0');
            $weiColumn($table, 'released_very_wei')->default('0');
            $weiColumn($table, 'liquidated_very_wei')->default('0');
            $table->string('status', 24)->default('awaiting_deposit')->index(); // awaiting_deposit | locked | partially_liquidated | released | liquidated | cancelled
            $table->timestamp('deposit_deadline_at')->index();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('collateral_journal_id')->nullable()->constrained('ledger_journals');
            $table->timestamps();
        });

        Schema::create('loan_repayments', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('loan_id')->constrained('loans');
            $table->foreignId('user_id')->constrained('users');
            $table->string('idempotency_key', 128)->unique();
            $table->unsignedBigInteger('amount_ngn_kobo');
            $table->unsignedBigInteger('principal_component_kobo');
            $table->unsignedBigInteger('interest_component_kobo');
            $table->string('payment_reference', 128);
            $table->foreignId('ledger_journal_id')->constrained('ledger_journals');
            $table->timestamp('paid_at');
            $table->timestamps();
        });

        Schema::create('liquidation_events', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('loan_id')->constrained('loans');
            $table->foreignId('collateral_position_id')->constrained('collateral_positions');
            $table->foreignId('triggered_by_staff_id')->nullable()->constrained('staff_users');
            $table->foreignId('approved_by_staff_id')->nullable()->constrained('staff_users');
            $table->string('status', 24)->default('pending_approval')->index(); // pending_approval | executed | cancelled
            $table->string('liquidation_type', 16)->default('full'); // partial | full
            $table->unsignedInteger('ltv_bps_at_trigger');
            $table->unsignedBigInteger('valuation_rate_kobo_per_very');
            $weiColumn($table, 'collateral_liquidated_wei')->default('0');
            $table->unsignedBigInteger('gross_ngn_proceeds_kobo')->default(0);
            $table->unsignedBigInteger('debt_settled_kobo')->default(0);
            $table->unsignedBigInteger('penalty_kobo')->default(0);
            $weiColumn($table, 'surplus_very_wei')->default('0');
            $table->string('reason', 255);
            $table->foreignId('ledger_journal_id')->nullable()->constrained('ledger_journals');
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('liquidation_events');
        Schema::dropIfExists('loan_repayments');
        Schema::dropIfExists('collateral_positions');
        Schema::dropIfExists('loans');
        Schema::dropIfExists('lending_positions');
        Schema::dropIfExists('lending_pools');
    }
};
