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

        Schema::create('escrow_wallet_configuration', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->foreignId('network_id')->constrained('blockchain_networks');
            $table->string('address', 42)->unique();
            $table->string('label', 80);
            $weiColumn($table, 'max_liability_wei');
            $weiColumn($table, 'current_open_liability_wei')->default('0');
            $weiColumn($table, 'high_value_threshold_wei');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('blockchain_transactions', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->foreignId('network_id')->constrained('blockchain_networks');
            $table->string('tx_hash', 66)->unique();
            $table->string('from_address', 42)->index();
            $table->string('to_address', 42)->nullable()->index();
            $weiColumn($table, 'value_wei');
            $table->unsignedBigInteger('block_number')->nullable()->index();
            $table->string('block_hash', 66)->nullable();
            $table->boolean('receipt_status')->nullable();
            $table->unsignedInteger('confirmations')->default(0);
            $table->json('raw_payload')->nullable();
            $table->string('rpc_provider', 128);
            $table->timestamp('first_seen_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('blockchain_transaction_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blockchain_transaction_id')->constrained('blockchain_transactions')->cascadeOnDelete();
            $table->string('event_type', 48);
            $table->unsignedBigInteger('block_number')->nullable();
            $table->string('block_hash', 66)->nullable();
            $table->json('details')->nullable();
            $table->timestamp('observed_at');
            $table->timestamps();
        });

        Schema::create('escrow_deposits', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('p2p_orders');
            $table->string('tx_hash', 66)->unique();
            $table->foreignId('blockchain_transaction_id')->nullable()->constrained('blockchain_transactions');
            $table->string('from_address', 42)->index();
            $table->string('to_address', 42)->index();
            $weiColumn($table, 'amount_wei');
            $table->string('status', 24)->default('submitted')->index(); // submitted|confirming|confirmed|exception|refunded
            $table->string('exception_reason', 64)->nullable()->index();
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users');
            $table->foreignId('reviewed_by_staff_id')->nullable()->constrained('staff_users');
            $table->text('resolution_notes')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('escrow_releases', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('p2p_orders');
            $table->string('idempotency_key', 128)->unique();
            $table->string('destination_address', 42);
            $weiColumn($table, 'gross_amount_wei');
            $weiColumn($table, 'fee_wei');
            $weiColumn($table, 'net_amount_wei');
            $weiColumn($table, 'gas_cost_wei')->default('0');
            $table->string('tx_hash', 66)->nullable()->unique();
            $table->string('status', 24)->default('pending')->index(); // pending|approval_required|broadcast|confirmed|failed
            $table->boolean('requires_dual_approval')->default(false);
            $table->string('initiated_by_type', 64);
            $table->unsignedBigInteger('initiated_by_id')->nullable();
            $table->foreignId('approved_by_staff_id')->nullable()->constrained('staff_users');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('broadcast_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('escrow_refunds', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('p2p_orders');
            $table->foreignId('escrow_deposit_id')->nullable()->constrained('escrow_deposits');
            $table->string('idempotency_key', 128)->unique();
            $table->string('destination_address', 42);
            $weiColumn($table, 'amount_wei');
            $weiColumn($table, 'gas_deducted_wei')->default('0');
            $table->string('tx_hash', 66)->nullable()->unique();
            $table->string('status', 24)->default('pending')->index(); // pending|approval_required|broadcast|confirmed|failed
            $table->string('reason', 255);
            $table->boolean('requires_dual_approval')->default(false);
            $table->foreignId('initiated_by_staff_id')->nullable()->constrained('staff_users');
            $table->foreignId('approved_by_staff_id')->nullable()->constrained('staff_users');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('escrow_refunds');
        Schema::dropIfExists('escrow_releases');
        Schema::dropIfExists('escrow_deposits');
        Schema::dropIfExists('blockchain_transaction_events');
        Schema::dropIfExists('blockchain_transactions');
        Schema::dropIfExists('escrow_wallet_configuration');
    }
};
