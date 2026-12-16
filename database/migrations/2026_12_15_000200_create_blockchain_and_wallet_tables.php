<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blockchain_networks', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 64);
            $table->unsignedBigInteger('chain_id')->unique();
            $table->string('native_symbol', 16);
            $table->unsignedTinyInteger('native_decimals')->default(18);
            $table->string('rpc_url');
            $table->string('explorer_url');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('user_wallet_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('network_id')->constrained('blockchain_networks');
            $table->string('address', 42)->index();
            // Null when deactivated so active VeryChain addresses remain globally unique across users.
            $table->string('active_address_lock', 42)->nullable()->unique();
            $table->string('label', 64)->nullable();
            $table->boolean('is_primary')->default(true);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('cooling_off_until')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_active']);
        });

        Schema::create('wallet_balance_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_address_id')->constrained('user_wallet_addresses')->cascadeOnDelete();
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                $table->string('balance_wei', 78);
            } else {
                $table->decimal('balance_wei', 38, 0);
            }
            $table->unsignedBigInteger('block_number')->nullable();
            $table->string('rpc_provider', 64);
            $table->boolean('is_stale')->default(false);
            $table->string('error_message', 255)->nullable();
            $table->timestamp('synced_at');
            $table->timestamps();

            $table->index(['wallet_address_id', 'synced_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_balance_snapshots');
        Schema::dropIfExists('user_wallet_addresses');
        Schema::dropIfExists('blockchain_networks');
    }
};
