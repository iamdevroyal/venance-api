<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\AdminAudit\Models\SystemSetting;
use Illuminate\Database\Seeder;

class SystemSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            [
                'key' => 'emergency_pause',
                'value' => 'false',
                'value_type' => 'boolean',
                'description' => 'Global emergency pause for new orders and escrow releases.',
            ],
            [
                'key' => 'active_tos_version',
                'value' => '2026.12.1',
                'value_type' => 'string',
                'description' => 'Required Terms of Service version for customer onboarding.',
            ],
            [
                'key' => 'active_privacy_version',
                'value' => '2026.12.1',
                'value_type' => 'string',
                'description' => 'Required Privacy Notice version for customer onboarding.',
            ],
            [
                'key' => 'active_risk_disclosure_version',
                'value' => '2026.12.1',
                'value_type' => 'string',
                'description' => 'Required Risk Disclosure version for customer onboarding.',
            ],
            [
                'key' => 'swaps_enabled',
                'value' => config('venance.swaps.enabled') ? 'true' : 'false',
                'value_type' => 'boolean',
                'description' => 'Enable instant VERY <-> NGN swaps once live liquidity and settlement rails are approved.',
            ],
            [
                'key' => 'swaps_quote_ttl_seconds',
                'value' => (string) config('venance.swaps.quote_ttl_seconds', 30),
                'value_type' => 'integer',
                'description' => 'Editable executable swap quote expiry window in seconds.',
            ],
            [
                'key' => 'swaps_fee_bps',
                'value' => (string) config('venance.swaps.fee_bps', 50),
                'value_type' => 'integer',
                'description' => 'Editable instant swap fee in basis points.',
            ],
            [
                'key' => 'swaps_min_kyc_tier',
                'value' => (string) config('venance.swaps.min_kyc_tier', 1),
                'value_type' => 'integer',
                'description' => 'Minimum customer KYC tier required to request or execute swaps.',
            ],
            [
                'key' => 'swaps_min_very_wei',
                'value' => (string) config('venance.swaps.min_very_wei', '1000000000000000000'),
                'value_type' => 'string',
                'description' => 'Minimum swap size in VERY wei.',
            ],
            [
                'key' => 'swaps_max_very_wei',
                'value' => (string) config('venance.swaps.max_very_wei', '5000000000000000000000'),
                'value_type' => 'string',
                'description' => 'Maximum swap size in VERY wei.',
            ],
            [
                'key' => 'swaps_max_deviation_bps',
                'value' => (string) config('venance.swaps.max_deviation_bps', 500),
                'value_type' => 'integer',
                'description' => 'Maximum allowed quote deviation from healthy market reference in basis points.',
            ],
            [
                'key' => 'store_enabled',
                'value' => config('venance.store.enabled') ? 'true' : 'false',
                'value_type' => 'boolean',
                'description' => 'Enable VERY Store airtime, data, and gift card checkout once live VAS provider rail is approved.',
            ],
            [
                'key' => 'store_fee_bps',
                'value' => (string) config('venance.store.fee_bps', 150),
                'value_type' => 'integer',
                'description' => 'Editable VERY Store service fee in basis points.',
            ],
            [
                'key' => 'store_min_kyc_tier',
                'value' => (string) config('venance.store.min_kyc_tier', 1),
                'value_type' => 'integer',
                'description' => 'Minimum customer KYC tier required to place VERY Store orders.',
            ],
            [
                'key' => 'store_payment_ttl_minutes',
                'value' => (string) config('venance.store.payment_ttl_minutes', 15),
                'value_type' => 'integer',
                'description' => 'Payment expiry window in minutes for VERY Store orders.',
            ],
            [
                'key' => 'store_max_order_kobo',
                'value' => (string) config('venance.store.max_order_kobo', 10000000),
                'value_type' => 'integer',
                'description' => 'Maximum single VERY Store order value in NGN kobo.',
            ],
            [
                'key' => 'earn_enabled',
                'value' => config('venance.lending.earn_enabled') ? 'true' : 'false',
                'value_type' => 'boolean',
                'description' => 'Enable VERY Earn supply pools once legal, segregated custody, and yield controls are approved.',
            ],
            [
                'key' => 'loans_enabled',
                'value' => config('venance.lending.loans_enabled') ? 'true' : 'false',
                'value_type' => 'boolean',
                'description' => 'Enable over-collateralized NGN loans against VERY once legal, underwriting, and liquidation gates pass.',
            ],
            [
                'key' => 'lending_min_kyc_tier',
                'value' => (string) config('venance.lending.min_kyc_tier', 2),
                'value_type' => 'integer',
                'description' => 'Minimum KYC tier required for Earn supply and Collateral borrowing.',
            ],
            [
                'key' => 'loans_initial_ltv_bps',
                'value' => (string) config('venance.lending.initial_ltv_bps', 5000),
                'value_type' => 'integer',
                'description' => 'Maximum initial Loan-to-Value in basis points (default 5000 = 50%).',
            ],
            [
                'key' => 'loans_margin_call_ltv_bps',
                'value' => (string) config('venance.lending.margin_call_ltv_bps', 6500),
                'value_type' => 'integer',
                'description' => 'Margin call warning LTV threshold in basis points (default 6500 = 65%).',
            ],
            [
                'key' => 'loans_liquidation_ltv_bps',
                'value' => (string) config('venance.lending.liquidation_ltv_bps', 7500),
                'value_type' => 'integer',
                'description' => 'Liquidation LTV threshold in basis points (default 7500 = 75%).',
            ],
            [
                'key' => 'loans_base_apr_bps',
                'value' => (string) config('venance.lending.base_apr_bps', 1800),
                'value_type' => 'integer',
                'description' => 'Annualized loan interest rate in basis points (default 1800 = 18% APR).',
            ],
            [
                'key' => 'loans_origination_fee_bps',
                'value' => (string) config('venance.lending.origination_fee_bps', 100),
                'value_type' => 'integer',
                'description' => 'Loan origination fee in basis points.',
            ],
            [
                'key' => 'loans_liquidation_penalty_bps',
                'value' => (string) config('venance.lending.liquidation_penalty_bps', 500),
                'value_type' => 'integer',
                'description' => 'Collateral liquidation penalty fee in basis points.',
            ],
            [
                'key' => 'loans_cure_period_hours',
                'value' => (string) config('venance.lending.cure_period_hours', 24),
                'value_type' => 'integer',
                'description' => 'Grace period in hours after margin call before cure deadline expires.',
            ],
            [
                'key' => 'loans_stale_price_ttl_minutes',
                'value' => (string) config('venance.lending.stale_price_ttl_minutes', 30),
                'value_type' => 'integer',
                'description' => 'Maximum age in minutes of market median snapshot permitted for loan origination.',
            ],
            [
                'key' => 'earn_platform_fee_bps',
                'value' => (string) config('venance.lending.earn_platform_fee_bps', 1000),
                'value_type' => 'integer',
                'description' => 'Platform fee share of accrued Earn yield in basis points.',
            ],
        ];

        foreach ($defaults as $setting) {
            SystemSetting::query()->firstOrCreate(
                ['key' => $setting['key']],
                $setting,
            );
        }
    }
}
