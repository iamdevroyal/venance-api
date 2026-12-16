<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('payment_methods')->updateOrInsert(
            ['code' => 'ngn_bank_transfer'],
            [
                'name' => 'Nigerian Bank Transfer (Direct P2P)',
                'currency_code' => 'NGN',
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }
}
