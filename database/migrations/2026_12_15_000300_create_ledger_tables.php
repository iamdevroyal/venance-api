<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $isSqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::create('ledger_accounts', function (Blueprint $table) use ($isSqlite) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 128);
            $table->string('asset_code', 16)->index();
            $table->string('normal_balance', 8); // debit | credit
            if ($isSqlite) {
                $table->string('balance_base_units', 78)->default('0');
            } else {
                $table->decimal('balance_base_units', 38, 0)->default(0);
            }
            $table->boolean('is_system')->default(true);
            $table->timestamps();
        });

        Schema::create('ledger_journals', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 128)->unique();
            $table->string('journal_type', 16)->default('standard'); // standard | reversing
            $table->foreignId('reverses_journal_id')->nullable()->constrained('ledger_journals');
            $table->string('reference_type', 64)->nullable();
            $table->string('reference_id', 64)->nullable();
            $table->string('description', 255);
            $table->string('posted_by_type', 64)->nullable();
            $table->unsignedBigInteger('posted_by_id')->nullable();
            $table->timestamp('posted_at');
            $table->timestamps();

            $table->index(['reference_type', 'reference_id']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) use ($isSqlite) {
            $table->id();
            $table->foreignId('journal_id')->constrained('ledger_journals');
            $table->foreignId('account_id')->constrained('ledger_accounts');
            $table->string('direction', 8); // debit | credit
            $table->string('asset_code', 16);
            if ($isSqlite) {
                $table->string('amount_base_units', 78);
            } else {
                $table->decimal('amount_base_units', 38, 0);
            }
            $table->timestamp('created_at');

            $table->index(['account_id', 'created_at']);
            $table->index(['journal_id', 'direction']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('ledger_journals');
        Schema::dropIfExists('ledger_accounts');
    }
};
