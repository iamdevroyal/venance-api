<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LiquiditySourceSeeder extends Seeder
{
    public function run(): void
    {
        $sources = [
            [
                'code' => 'platform_inventory_very',
                'name' => 'Platform Funded VERY Inventory',
                'source_type' => 'platform_inventory',
                'asset_code' => 'VERY',
                'available_balance_base_units' => '0',
                'reserved_balance_base_units' => '0',
                'indicative_rate_kobo_per_very' => null,
                'is_active' => true,
            ],
            [
                'code' => 'platform_inventory_ngn',
                'name' => 'Platform Funded NGN Inventory',
                'source_type' => 'platform_inventory',
                'asset_code' => 'NGN',
                'available_balance_base_units' => '0',
                'reserved_balance_base_units' => '0',
                'indicative_rate_kobo_per_very' => null,
                'is_active' => true,
            ],
        ];

        foreach ($sources as $source) {
            DB::table('liquidity_sources')->updateOrInsert(
                ['code' => $source['code']],
                array_merge($source, [
                    'updated_at' => now(),
                    'created_at' => now(),
                ]),
            );
        }
    }
}
