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

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('name', 100);
            $table->string('currency_code', 8)->default('NGN');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('user_payout_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods');
            $table->string('bank_code', 16);
            $table->string('bank_name', 100);
            $table->string('account_number', 20);
            $table->string('account_name', 160);
            $table->unsignedTinyInteger('kyc_name_match_score')->default(0);
            $table->boolean('kyc_name_matched')->default(false);
            $table->boolean('is_verified')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['user_id', 'is_active']);
        });

        Schema::create('p2p_advertisements', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('side', 8)->index(); // buy | sell (maker intent)
            $table->string('asset_code', 16)->default('VERY');
            $table->string('fiat_currency', 8)->default('NGN');
            $table->unsignedBigInteger('price_kobo_per_very');
            $weiColumn($table, 'total_quantity_wei');
            $weiColumn($table, 'available_quantity_wei');
            $weiColumn($table, 'min_order_wei');
            $weiColumn($table, 'max_order_wei');
            $table->foreignId('payment_method_id')->constrained('payment_methods');
            $table->foreignId('payout_account_id')->nullable()->constrained('user_payout_accounts');
            $table->text('terms')->nullable();
            $table->string('status', 16)->default('active')->index(); // active | paused | closed
            $table->timestamps();
        });

        Schema::create('p2p_orders', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('advertisement_id')->constrained('p2p_advertisements');
            $table->foreignId('maker_id')->constrained('users');
            $table->foreignId('taker_id')->constrained('users');
            $table->foreignId('very_seller_id')->constrained('users');
            $table->foreignId('very_buyer_id')->constrained('users');
            $table->string('seller_linked_address', 42);
            $table->string('buyer_destination_address', 42);
            $table->foreignId('payout_account_id')->constrained('user_payout_accounts');
            $table->string('escrow_address', 42);
            $table->unsignedBigInteger('price_kobo_per_very');
            $weiColumn($table, 'base_very_amount_wei');
            $weiColumn($table, 'unique_suffix_wei');
            $weiColumn($table, 'expected_deposit_wei')->index();
            // Non-null only while order is open so DB enforces unique expected amounts without full-table locks.
            $table->string('open_expected_deposit_lock', 78)->nullable()->unique();
            $table->unsignedBigInteger('fiat_amount_kobo');
            $weiColumn($table, 'fee_wei');
            $table->string('status', 36)->index();
            $table->timestamp('deposit_deadline_at');
            $table->timestamp('payment_deadline_at')->nullable();
            $table->timestamp('escrow_funded_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('p2p_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('p2p_orders')->cascadeOnDelete();
            $table->string('from_status', 36)->nullable();
            $table->string('to_status', 36);
            $table->string('actor_type', 64);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');

            $table->index(['order_id', 'created_at']);
        });

        Schema::create('p2p_order_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('p2p_orders')->cascadeOnDelete();
            $table->string('sender_type', 64);
            $table->unsignedBigInteger('sender_id');
            $table->text('body');
            $table->timestamp('created_at');
        });

        Schema::create('payment_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('p2p_orders')->cascadeOnDelete();
            $table->foreignId('payer_user_id')->constrained('users');
            $table->foreignId('payout_account_id')->constrained('user_payout_accounts');
            $table->unsignedBigInteger('amount_kobo');
            $table->string('currency_code', 8)->default('NGN');
            $table->string('payment_reference', 128)->nullable();
            $table->string('evidence_path', 255)->nullable();
            $table->string('verification_source', 48)->default('manual_counterparty');
            $table->string('status', 32)->default('marked_sent')->index();
            $table->string('verified_by_type', 64)->nullable();
            $table->unsignedBigInteger('verified_by_id')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_records');
        Schema::dropIfExists('p2p_order_messages');
        Schema::dropIfExists('p2p_order_events');
        Schema::dropIfExists('p2p_orders');
        Schema::dropIfExists('p2p_advertisements');
        Schema::dropIfExists('user_payout_accounts');
        Schema::dropIfExists('payment_methods');
    }
};
