<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\PolicyConsent;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\MarketData\Models\MarketTrade;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class LocalDevDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            return;
        }

        $network = BlockchainNetwork::query()->where('chain_id', 4613)->firstOrFail();
        $method = PaymentMethod::query()->where('code', 'ngn_bank_transfer')->firstOrFail();

        StaffUser::query()->updateOrCreate(
            ['email' => 'admin@venance.ng'],
            [
                'name' => 'Venance Operations Admin',
                'password' => 'AdminPass!123',
                'role' => StaffRole::SuperAdmin,
                'is_active' => true,
            ],
        );

        $customer = $this->upsertCustomer(
            phone: '+2348011112222',
            first: 'Ngozi',
            last: 'Okonkwo',
            email: 'ngozi@venance.ng',
            walletAddress: '0x1111111111111111111111111111111111111111',
            bankCode: '058',
            bankName: 'GTBank',
            accountNumber: '0123456789',
            networkId: $network->id,
            methodId: $method->id,
        );

        $maker = $this->upsertCustomer(
            phone: '+2348022223333',
            first: 'Chidi',
            last: 'Okafor',
            email: 'chidi@venance.ng',
            walletAddress: '0x2222222222222222222222222222222222222222',
            bankCode: '044',
            bankName: 'Access Bank',
            accountNumber: '0987654321',
            networkId: $network->id,
            methodId: $method->id,
        );

        $makerPayout = UserPayoutAccount::query()->where('user_id', $maker->id)->firstOrFail();

        $sellAd = P2PAdvertisement::query()->updateOrCreate(
            ['user_id' => $maker->id, 'side' => AdSide::Sell],
            [
                'asset_code' => 'VERY',
                'fiat_currency' => 'NGN',
                'price_kobo_per_very' => 15000,
                'total_quantity_wei' => '500000000000000000000',
                'available_quantity_wei' => '500000000000000000000',
                'min_order_wei' => '1000000000000000000',
                'max_order_wei' => '100000000000000000000',
                'payment_method_id' => $method->id,
                'payout_account_id' => $makerPayout->id,
                'terms' => 'Direct Nigerian bank transfer only. Account holder name must match KYC profile.',
                'status' => 'active',
            ],
        );

        P2PAdvertisement::query()->updateOrCreate(
            ['user_id' => $maker->id, 'side' => AdSide::Buy],
            [
                'asset_code' => 'VERY',
                'fiat_currency' => 'NGN',
                'price_kobo_per_very' => 14800,
                'total_quantity_wei' => '300000000000000000000',
                'available_quantity_wei' => '300000000000000000000',
                'min_order_wei' => '1000000000000000000',
                'max_order_wei' => '50000000000000000000',
                'payment_method_id' => $method->id,
                'payout_account_id' => null,
                'terms' => 'Fast NGN settlement after 12 VeryChain confirmations.',
                'status' => 'active',
            ],
        );

        if (MarketTrade::query()->count() === 0) {
            foreach ([14900, 15000, 15050, 15000] as $idx => $price) {
                $demoOrder = P2POrder::query()->firstOrCreate(
                    ['reference' => 'P2P-DEMO-'.($idx + 1)],
                    [
                        'advertisement_id' => $sellAd->id,
                        'maker_id' => $maker->id,
                        'taker_id' => $customer->id,
                        'very_seller_id' => $maker->id,
                        'very_buyer_id' => $customer->id,
                        'seller_linked_address' => '0x2222222222222222222222222222222222222222',
                        'buyer_destination_address' => '0x1111111111111111111111111111111111111111',
                        'payout_account_id' => $makerPayout->id,
                        'escrow_address' => strtolower((string) config('venance.escrow.shared_address')),
                        'price_kobo_per_very' => $price,
                        'base_very_amount_wei' => '25000000000000000000',
                        'unique_suffix_wei' => (string) ($idx + 11),
                        'expected_deposit_wei' => '250000000000000000'.($idx + 11),
                        'fiat_amount_kobo' => $price * 25,
                        'fee_wei' => '125000000000000000',
                        'status' => OrderStatus::Completed,
                        'deposit_deadline_at' => now()->addMinutes(15),
                        'completed_at' => now()->subMinutes(30 - ($idx * 5)),
                    ],
                );

                MarketTrade::query()->create([
                    'order_id' => $demoOrder->id,
                    'asset_code' => 'VERY',
                    'fiat_currency' => 'NGN',
                    'price_kobo_per_very' => $price,
                    'volume_wei' => '25000000000000000000',
                    'fiat_amount_kobo' => $price * 25,
                    'is_valid_for_index' => true,
                    'executed_at' => now()->subMinutes(30 - ($idx * 5)),
                ]);
            }
        }
    }

    private function upsertCustomer(
        string $phone,
        string $first,
        string $last,
        string $email,
        string $walletAddress,
        string $bankCode,
        string $bankName,
        string $accountNumber,
        int $networkId,
        int $methodId,
    ): User {
        $user = User::query()->updateOrCreate(
            ['phone' => $phone],
            [
                'recovery_email' => $email,
                'pin_hash' => Hash::make('123456'),
                'status' => AccountStatus::Active,
                'kyc_tier' => 2,
                'phone_verified_at' => now(),
            ],
        );

        UserProfile::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'first_name' => $first,
                'last_name' => $last,
                'country_code' => 'NG',
            ],
        );

        foreach (['tos', 'privacy', 'risk_disclosure'] as $policyType) {
            PolicyConsent::query()->firstOrCreate(
                ['user_id' => $user->id, 'policy_type' => $policyType, 'policy_version' => '2026.12.1'],
                ['accepted_at' => now(), 'ip_address' => '127.0.0.1', 'user_agent' => 'LocalDevDemoSeeder'],
            );
        }

        UserWalletAddress::query()->updateOrCreate(
            ['user_id' => $user->id, 'address' => strtolower($walletAddress)],
            [
                'network_id' => $networkId,
                'active_address_lock' => strtolower($walletAddress),
                'is_primary' => true,
                'is_active' => true,
                'label' => 'Primary VeryWallet',
            ],
        );

        UserPayoutAccount::query()->updateOrCreate(
            ['user_id' => $user->id, 'account_number' => $accountNumber],
            [
                'payment_method_id' => $methodId,
                'bank_code' => $bankCode,
                'bank_name' => $bankName,
                'account_name' => "{$first} {$last}",
                'kyc_name_match_score' => 100,
                'kyc_name_matched' => true,
                'is_verified' => true,
                'is_active' => true,
            ],
        );

        return $user;
    }
}
