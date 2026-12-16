<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LendingPoolSeeder extends Seeder
{
    public function run(): void
    {
        $poolAddress = strtolower((string) config('venance.lending.earn_pool_address'));

        DB::table('lending_pools')->updateOrInsert(
            ['code' => 'very_utilization_pool_v1'],
            [
                'name' => 'VERY Utilization Lending Pool (Variable)',
                'asset_code' => 'VERY',
                'pool_wallet_address' => $poolAddress,
                'product_terms_version' => '2026.12.1',
                'risk_disclosure_summary' => 'Variable returns depend strictly on real borrower utilization and repayments. Yield is not guaranteed, principal is exposed to utilization liquidity and smart/operational risk, and this is a lending pool rather than protocol staking.',
                'yield_model' => 'utilization_variable',
                'base_apr_bps' => 400,
                'utilization_multiplier_bps' => 1200,
                'platform_fee_bps' => (int) config('venance.lending.earn_platform_fee_bps', 1000),
                'capacity_wei' => '100000000000000000000000', // 100,000 VERY cap
                'total_supplied_wei' => '0',
                'total_borrowed_wei' => '0',
                'accrued_yield_wei' => '0',
                'min_deposit_wei' => '10000000000000000000', // 10 VERY
                'max_user_concentration_bps' => 2500, // 25% of pool capacity max per user
                'lockup_days' => 7,
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }
}
