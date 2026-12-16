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

        Schema::create('store_products', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('provider_code', 32)->index(); // vtpass | reloadly | sandbox
            $table->string('provider_product_code', 96);
            $table->string('category', 32)->index(); // airtime | data | gift_card | digital
            $table->string('name', 160);
            $table->string('description', 500)->nullable();
            $table->string('country_code', 8)->default('NG');
            $table->string('currency_code', 8)->default('NGN');
            $table->string('denomination_type', 16)->default('range'); // fixed | range
            $table->unsignedBigInteger('min_amount_kobo');
            $table->unsignedBigInteger('max_amount_kobo');
            $table->unsignedBigInteger('fixed_amount_kobo')->nullable();
            $table->string('delivery_expectation', 160)->default('Instant digital delivery');
            $table->boolean('accepts_very')->default(true);
            $table->boolean('accepts_ngn')->default(true);
            $table->boolean('is_active')->default(true)->index();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('store_orders', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('product_id')->constrained('store_products');
            $table->string('category', 32)->index();
            $table->string('provider_code', 32);
            $table->string('idempotency_key', 128)->unique();
            $table->string('payment_method', 24); // very_escrow | ngn
            $table->string('recipient_identifier', 160);
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('denomination_kobo');
            $table->unsignedBigInteger('subtotal_kobo');
            $table->unsignedBigInteger('fee_kobo');
            $table->unsignedBigInteger('total_ngn_kobo');
            $table->unsignedBigInteger('rate_kobo_per_very')->nullable();
            $weiColumn($table, 'base_very_amount_wei')->nullable();
            $weiColumn($table, 'unique_suffix_wei')->nullable();
            $weiColumn($table, 'expected_very_deposit_wei')->nullable();
            $table->string('open_expected_deposit_lock', 78)->nullable()->unique();
            $table->string('escrow_address', 42)->nullable();
            $table->string('sender_linked_address', 42)->nullable();
            $table->string('deposit_tx_hash', 66)->nullable()->unique();
            $table->string('payment_reference', 128)->nullable();
            $table->string('provider_reference', 128)->nullable()->index();
            $table->string('status', 24)->default('initiated')->index(); // initiated | payment_pending | paid | processing | fulfilled | failed | refund_pending | refunded
            $table->foreignId('payment_journal_id')->nullable()->constrained('ledger_journals');
            $table->foreignId('fulfilment_journal_id')->nullable()->constrained('ledger_journals');
            $table->foreignId('refund_journal_id')->nullable()->constrained('ledger_journals');
            $table->string('failure_reason', 255)->nullable();
            $table->json('receipt_payload')->nullable();
            $table->timestamp('payment_deadline_at')->index();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('provider_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('store_orders');
            $table->string('provider_code', 32);
            $table->string('operation', 24); // purchase | status_query
            $table->string('request_reference', 64)->unique();
            $table->string('provider_transaction_id', 128)->nullable()->index();
            $table->string('idempotency_key', 128)->unique();
            $table->string('status', 24)->default('pending')->index(); // pending | succeeded | failed | timeout
            $table->unsignedBigInteger('amount_kobo');
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error_message', 255)->nullable();
            $table->unsignedInteger('attempt_number')->default(1);
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_transactions');
        Schema::dropIfExists('store_orders');
        Schema::dropIfExists('store_products');
    }
};
