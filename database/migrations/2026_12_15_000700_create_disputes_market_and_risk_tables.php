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

        Schema::create('disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('p2p_orders');
            $table->foreignId('opened_by_user_id')->constrained('users');
            $table->foreignId('assigned_staff_id')->nullable()->constrained('staff_users');
            $table->string('reason_code', 64);
            $table->text('description');
            $table->string('status', 32)->default('open')->index();
            $table->text('resolution_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('market_trades', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('p2p_orders');
            $table->string('asset_code', 16)->default('VERY');
            $table->string('fiat_currency', 8)->default('NGN');
            $table->unsignedBigInteger('price_kobo_per_very');
            $weiColumn($table, 'volume_wei');
            $table->unsignedBigInteger('fiat_amount_kobo');
            $table->boolean('is_valid_for_index')->default(true)->index();
            $table->timestamp('executed_at')->index();
            $table->timestamps();
        });

        Schema::create('market_price_snapshots', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->string('asset_code', 16)->default('VERY');
            $table->string('fiat_currency', 8)->default('NGN');
            $table->string('window_label', 16)->default('24h');
            $table->unsignedBigInteger('latest_price_kobo')->nullable();
            $table->unsignedBigInteger('median_price_kobo')->nullable();
            $table->unsignedBigInteger('vwap_price_kobo')->nullable();
            $table->unsignedBigInteger('best_buy_kobo')->nullable();
            $table->unsignedBigInteger('best_sell_kobo')->nullable();
            $table->unsignedBigInteger('spread_kobo')->nullable();
            $table->unsignedInteger('trade_count')->default(0);
            $weiColumn($table, 'total_volume_wei');
            $table->string('confidence_level', 16)->default('insufficient'); // insufficient|low|normal
            $table->timestamp('calculated_at')->index();
            $table->timestamps();
        });

        Schema::create('fees', function (Blueprint $table) use ($weiColumn) {
            $table->id();
            $table->foreignId('order_id')->constrained('p2p_orders');
            $table->string('asset_code', 16)->default('VERY');
            $weiColumn($table, 'fee_wei');
            $table->foreignId('ledger_journal_id')->nullable()->constrained('ledger_journals');
            $table->timestamp('recorded_at');
            $table->timestamps();
        });

        Schema::create('risk_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('order_id')->nullable()->constrained('p2p_orders');
            $table->foreignId('escrow_deposit_id')->nullable()->constrained('escrow_deposits');
            $table->string('alert_type', 64)->index();
            $table->string('severity', 16)->default('medium'); // low|medium|high|critical
            $table->string('status', 24)->default('open')->index(); // open|acknowledged|resolved
            $table->json('details')->nullable();
            $table->foreignId('resolved_by_staff_id')->nullable()->constrained('staff_users');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('compliance_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('order_id')->nullable()->constrained('p2p_orders');
            $table->string('case_type', 64);
            $table->string('status', 24)->default('open')->index();
            $table->text('summary');
            $table->foreignId('assigned_staff_id')->nullable()->constrained('staff_users');
            $table->timestamps();
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('order_id')->nullable()->constrained('p2p_orders');
            $table->string('subject', 160);
            $table->string('status', 24)->default('open')->index();
            $table->foreignId('assigned_staff_id')->nullable()->constrained('staff_users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('compliance_cases');
        Schema::dropIfExists('risk_alerts');
        Schema::dropIfExists('fees');
        Schema::dropIfExists('market_price_snapshots');
        Schema::dropIfExists('market_trades');
        Schema::dropIfExists('disputes');
    }
};
