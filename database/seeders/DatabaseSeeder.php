<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            BlockchainNetworkSeeder::class,
            SystemLedgerSeeder::class,
            SystemSettingsSeeder::class,
            PaymentMethodSeeder::class,
            EscrowConfigurationSeeder::class,
            LiquiditySourceSeeder::class,
            StoreProductSeeder::class,
            LendingPoolSeeder::class,
        ]);
    }
}
