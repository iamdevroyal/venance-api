<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StoreProductSeeder extends Seeder
{
    public function run(): void
    {
        $products = [
            [
                'code' => 'ng_mtn_airtime',
                'provider_code' => 'vtpass',
                'provider_product_code' => 'mtn',
                'category' => 'airtime',
                'name' => 'MTN Nigeria Airtime',
                'description' => 'Instant VTU mobile airtime recharge for MTN Nigeria lines.',
                'country_code' => 'NG',
                'currency_code' => 'NGN',
                'denomination_type' => 'range',
                'min_amount_kobo' => 10000, // ₦100
                'max_amount_kobo' => 5000000, // ₦50,000
                'fixed_amount_kobo' => null,
                'delivery_expectation' => 'Instant VTU delivery to recipient phone',
                'accepts_very' => true,
                'accepts_ngn' => true,
                'is_active' => true,
                'metadata' => json_encode(['network' => 'MTN', 'variation_code' => 'airtime']),
            ],
            [
                'code' => 'ng_airtel_airtime',
                'provider_code' => 'vtpass',
                'provider_product_code' => 'airtel',
                'category' => 'airtime',
                'name' => 'Airtel Nigeria Airtime',
                'description' => 'Instant VTU mobile airtime recharge for Airtel Nigeria lines.',
                'country_code' => 'NG',
                'currency_code' => 'NGN',
                'denomination_type' => 'range',
                'min_amount_kobo' => 10000,
                'max_amount_kobo' => 5000000,
                'fixed_amount_kobo' => null,
                'delivery_expectation' => 'Instant VTU delivery to recipient phone',
                'accepts_very' => true,
                'accepts_ngn' => true,
                'is_active' => true,
                'metadata' => json_encode(['network' => 'AIRTEL', 'variation_code' => 'airtime']),
            ],
            [
                'code' => 'ng_mtn_data_1500mb',
                'provider_code' => 'vtpass',
                'provider_product_code' => 'mtn-data',
                'category' => 'data',
                'name' => 'MTN 1.8GB Monthly Data Bundle',
                'description' => '30-day MTN Nigeria mobile data bundle.',
                'country_code' => 'NG',
                'currency_code' => 'NGN',
                'denomination_type' => 'fixed',
                'min_amount_kobo' => 150000, // ₦1,500
                'max_amount_kobo' => 150000,
                'fixed_amount_kobo' => 150000,
                'delivery_expectation' => 'Instant bundle activation on recipient MSISDN',
                'accepts_very' => true,
                'accepts_ngn' => true,
                'is_active' => true,
                'metadata' => json_encode(['network' => 'MTN', 'variation_code' => 'mtn-10mb-1000']),
            ],
            [
                'code' => 'ng_airtel_data_2gb',
                'provider_code' => 'vtpass',
                'provider_product_code' => 'airtel-data',
                'category' => 'data',
                'name' => 'Airtel 2GB Monthly Data Plan',
                'description' => '30-day Airtel Nigeria mobile data bundle.',
                'country_code' => 'NG',
                'currency_code' => 'NGN',
                'denomination_type' => 'fixed',
                'min_amount_kobo' => 150000,
                'max_amount_kobo' => 150000,
                'fixed_amount_kobo' => 150000,
                'delivery_expectation' => 'Instant bundle activation on recipient MSISDN',
                'accepts_very' => true,
                'accepts_ngn' => true,
                'is_active' => true,
                'metadata' => json_encode(['network' => 'AIRTEL', 'variation_code' => 'airt-1500']),
            ],
            [
                'code' => 'gift_card_apple_ng_5000',
                'provider_code' => 'reloadly',
                'provider_product_code' => 'RELOADLY-APPLE-NG-5000',
                'category' => 'gift_card',
                'name' => 'Apple App Store Gift Card (₦5,000)',
                'description' => 'Digital PIN voucher delivered immediately to your email.',
                'country_code' => 'NG',
                'currency_code' => 'NGN',
                'denomination_type' => 'fixed',
                'min_amount_kobo' => 500000, // ₦5,000
                'max_amount_kobo' => 500000,
                'fixed_amount_kobo' => 500000,
                'delivery_expectation' => 'Digital voucher code delivered immediately',
                'accepts_very' => true,
                'accepts_ngn' => true,
                'is_active' => true,
                'metadata' => json_encode(['brand' => 'Apple', 'delivery_method' => 'pin_code']),
            ],
        ];

        foreach ($products as $product) {
            DB::table('store_products')->updateOrInsert(
                ['code' => $product['code']],
                array_merge($product, [
                    'updated_at' => now(),
                    'created_at' => now(),
                ]),
            );
        }
    }
}
