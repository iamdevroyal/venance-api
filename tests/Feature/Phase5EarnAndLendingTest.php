<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\EarnLending\Jobs\MonitorCollateralHealthJob;
use App\Domains\EarnLending\Models\LendingPool;
use App\Domains\EarnLending\Models\LiquidationEvent;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\MarketData\Models\MarketTrade;
use App\Domains\MarketData\Services\MarketDataService;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase5EarnAndLendingTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_defaults_segregated_custody_earn_supply_lockup_and_withdrawal(): void
    {
        $this->seed(DatabaseSeeder::class);

        $wallet = '0x1414141414141414141414141414141414141414';
        $borrower = $this->createCustomer('+2348080000001', 'Ifeoma', 'Nwosu', $wallet, 2);
        $tier1User = $this->createCustomer('+2348080000002', 'Bala', 'Sani', '0x1515151515151515151515151515151515151515', 1);

        $admin = $this->createStaff('Lending Admin', 'admin-lend@venance.ng', StaffRole::Admin);
        $finance = $this->createStaff('Lending Finance', 'fin-lend@venance.ng', StaffRole::FinanceOperator);

        $userToken = $borrower->createToken('customer-api', ['customer'])->plainTextToken;
        $tier1Token = $tier1User->createToken('customer-api', ['customer'])->plainTextToken;
        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;
        $financeToken = $finance->createToken('staff-api', ['staff'])->plainTextToken;

        // 1. Public pools endpoint shows strict custody segregation and both gates disabled by default.
        $this->getJson('/api/v1/earn/pools')
            ->assertOk()
            ->assertJsonPath('earn_enabled', false)
            ->assertJsonPath('loans_enabled', false)
            ->assertJsonCount(1, 'pools');

        $this->withToken($financeToken)
            ->getJson('/api/v1/admin/lending/config')
            ->assertOk()
            ->assertJsonPath('config.custody_segregation.strictly_segregated', true);

        $pool = LendingPool::query()->where('code', 'very_utilization_pool_v1')->firstOrFail();
        $this->assertNotSame(config('venance.escrow.shared_address'), $pool->pool_wallet_address);

        // 2. Earn disabled by default -> 503.
        $this->app['auth']->forgetGuards();
        $this->withToken($userToken)
            ->postJson('/api/v1/earn/positions', [
                'pool_id' => $pool->id,
                'amount_wei' => '100000000000000000000', // 100 VERY
                'accept_terms' => true,
                'terms_version' => $pool->product_terms_version,
            ])
            ->assertStatus(503);

        // 3. Admin enables Earn with invalid monotonic LTV rejected & valid config audited.
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->patchJson('/api/v1/admin/lending/config', [
                'initial_ltv_bps' => 7000,
                'margin_call_ltv_bps' => 6500,
                'reason' => 'Invalid non-monotonic LTV check',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['initial_ltv_bps']);

        $this->withToken($adminToken)
            ->patchJson('/api/v1/admin/lending/config', [
                'earn_enabled' => true,
                'reason' => 'Enable Earn pool for verified testing',
            ])
            ->assertOk()
            ->assertJsonPath('config.earn_enabled', true);

        $this->assertDatabaseHas(AdminAuditLog::class, ['action' => 'lending.config_updated']);

        // 4. KYC Tier 1 blocked (min_kyc_tier = 2).
        $this->app['auth']->forgetGuards();
        $this->withToken($tier1Token)
            ->postJson('/api/v1/earn/positions', [
                'pool_id' => $pool->id,
                'amount_wei' => '100000000000000000000',
                'accept_terms' => true,
                'terms_version' => $pool->product_terms_version,
            ])
            ->assertForbidden();

        // 5. Initiate Earn supply and confirm deposit STRICTLY to segregated pool_wallet_address (P2P escrow address rejected!).
        $this->app['auth']->forgetGuards();
        $posRes = $this->withToken($userToken)
            ->postJson('/api/v1/earn/positions', [
                'pool_id' => $pool->id,
                'amount_wei' => '100000000000000000000',
                'accept_terms' => true,
                'terms_version' => $pool->product_terms_version,
            ])
            ->assertCreated()
            ->assertJsonPath('position.status', 'awaiting_deposit');

        $posId = $posRes->json('position.id');
        $expectedWei = $posRes->json('position.expected_deposit_wei');

        $wrongP2pDestHash = '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $validEarnHash = '0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $p2pEscrowAddress = strtolower((string) config('venance.escrow.shared_address'));

        $this->app->instance(BlockchainGatewayInterface::class, new class($wrongP2pDestHash, $validEarnHash, $wallet, $pool->pool_wallet_address, $p2pEscrowAddress, $expectedWei) implements BlockchainGatewayInterface {
            public function __construct(
                private readonly string $wrongHash,
                private readonly string $validHash,
                private readonly string $from,
                private readonly string $poolWallet,
                private readonly string $p2pEscrow,
                private readonly string $expectedWei,
            ) {
            }

            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 20050;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::zero(), 20050, 'rpc');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                if ($txHash === $this->wrongHash) {
                    return new ChainTransactionData($txHash, 4613, $this->from, $this->p2pEscrow, WeiAmount::fromWei($this->expectedWei), 20030, '0x'.str_repeat('1', 64), true, 20, 'rpc');
                }
                if ($txHash === $this->validHash) {
                    return new ChainTransactionData($txHash, 4613, $this->from, $this->poolWallet, WeiAmount::fromWei($this->expectedWei), 20035, '0x'.str_repeat('2', 64), true, 15, 'rpc');
                }

                return null;
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('3', 64);
            }
        });

        // Sending Earn deposit to P2P escrow address is rejected!
        $this->withToken($userToken)
            ->postJson("/api/v1/earn/positions/{$posId}/deposit-hash", [
                'tx_hash' => $wrongP2pDestHash,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tx_hash']);

        // Valid segregated deposit activates Earn position & lockup.
        $this->withToken($userToken)
            ->postJson("/api/v1/earn/positions/{$posId}/deposit-hash", [
                'tx_hash' => $validEarnHash,
            ])
            ->assertOk()
            ->assertJsonPath('position.status', 'active')
            ->assertJsonPath('position.open_expected_deposit_lock', null);

        // Lock-up prevents premature withdrawal, then succeeds after 8 days.
        $this->withToken($userToken)
            ->postJson("/api/v1/earn/positions/{$posId}/withdraw", [
                'idempotency_key' => 'wd-early-1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['position']);

        $this->travel(8)->days();

        // Previous 8-hour token expired; clear in-process guard cache so Sanctum checks expiry.
        $this->app['auth']->forgetGuards();
        $this->withToken($userToken)
            ->postJson("/api/v1/earn/positions/{$posId}/withdraw", [
                'idempotency_key' => 'wd-expired-token',
            ])
            ->assertUnauthorized();

        $freshUserToken = $borrower->createToken('customer-api', ['customer'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($freshUserToken)
            ->postJson("/api/v1/earn/positions/{$posId}/withdraw", [
                'idempotency_key' => 'wd-final-1',
            ])
            ->assertOk()
            ->assertJsonPath('position.status', 'withdrawn');

        $freshFinanceToken = $finance->createToken('staff-api', ['staff'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($freshFinanceToken)
            ->postJson('/api/v1/admin/lending/reconcile')
            ->assertOk()
            ->assertJsonPath('reconciled', true);
    }

    public function test_collateral_loan_stale_price_gate_ltv_repayment_margin_call_and_liquidation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $wallet1 = '0x1616161616161616161616161616161616161616';
        $wallet2 = '0x1717171717171717171717171717171717171717';
        $borrower1 = $this->createCustomer('+2348080000003', 'Emeka', 'Okafor', $wallet1, 2);
        $borrower2 = $this->createCustomer('+2348080000004', 'Damilola', 'Adebayo', $wallet2, 2);

        $payout1 = $this->createVerifiedPayout($borrower1, 'Okafor Emeka');
        $payout2 = $this->createVerifiedPayout($borrower2, 'Adebayo Damilola');

        $admin = $this->createStaff('Risk Admin', 'risk-lend@venance.ng', StaffRole::Admin);
        $token1 = $borrower1->createToken('customer-api', ['customer'])->plainTextToken;
        $token2 = $borrower2->createToken('customer-api', ['customer'])->plainTextToken;
        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;

        $this->withToken($adminToken)->patchJson('/api/v1/admin/lending/config', [
            'loans_enabled' => true,
            'reason' => 'Enable collateral loans for PostgreSQL verification',
        ])->assertOk();

        // Fund NGN lending capital (₦100,000 = 10,000,000 kobo).
        $this->withToken($adminToken)->postJson('/api/v1/admin/lending/capital/adjust', [
            'operation' => 'deposit',
            'amount_kobo' => 10000000,
            'reason' => 'Initial NGN lending capital funding',
            'idempotency_key' => 'lend-cap-1',
        ])->assertOk();

        // 1. Stale/thin market feed blocks borrowing!
        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->postJson('/api/v1/loans/apply', [
                'collateral_very_wei' => '200000000000000000000', // 200 VERY
                'principal_ngn_kobo' => 1000000,
                'payout_account_id' => $payout1->id,
                'accept_terms' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valuation']);

        // Seed 4 healthy trades at 15,000 kobo/VERY (200 VERY = 3,000,000 kobo; 50% initial LTV = 1,500,000 kobo max).
        $this->seedHealthyMarketTrades($borrower1, $borrower2, 15000, 4);
        $this->app->make(MarketDataService::class)->invalidateAndRefresh();

        // 2. Loan exceeding 50% Initial LTV is rejected!
        $this->withToken($token1)
            ->postJson('/api/v1/loans/apply', [
                'collateral_very_wei' => '200000000000000000000',
                'principal_ngn_kobo' => 1800000, // 60% LTV > 50%
                'payout_account_id' => $payout1->id,
                'accept_terms' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['principal_ngn_kobo']);

        // 3. Valid Loan #1 (200 VERY collateral, 1,200,000 kobo loan = 40% LTV) and Loan #2 (same sizing for liquidation test).
        $loan1Res = $this->withToken($token1)
            ->postJson('/api/v1/loans/apply', [
                'collateral_very_wei' => '200000000000000000000',
                'principal_ngn_kobo' => 1200000,
                'payout_account_id' => $payout1->id,
                'term_days' => 30,
                'accept_terms' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('loan.status', 'awaiting_collateral');

        $loan1Id = $loan1Res->json('loan.id');
        $vaultAddress = $loan1Res->json('loan.collateral_position.vault_address');
        $expectedWei1 = $loan1Res->json('loan.collateral_position.expected_deposit_wei');

        $this->app['auth']->forgetGuards();
        $loan2Res = $this->withToken($token2)
            ->postJson('/api/v1/loans/apply', [
                'collateral_very_wei' => '200000000000000000000',
                'principal_ngn_kobo' => 1200000,
                'payout_account_id' => $payout2->id,
                'term_days' => 30,
                'accept_terms' => true,
            ])
            ->assertCreated();

        $loan2Id = $loan2Res->json('loan.id');
        $expectedWei2 = $loan2Res->json('loan.collateral_position.expected_deposit_wei');

        $colHash1 = '0xcccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
        $colHash2 = '0xdddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

        $this->app->instance(BlockchainGatewayInterface::class, new class($colHash1, $colHash2, $wallet1, $wallet2, $vaultAddress, $expectedWei1, $expectedWei2) implements BlockchainGatewayInterface {
            public function __construct(
                private readonly string $hash1,
                private readonly string $hash2,
                private readonly string $w1,
                private readonly string $w2,
                private readonly string $vault,
                private readonly string $wei1,
                private readonly string $wei2,
            ) {
            }

            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 30050;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::zero(), 30050, 'rpc');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                if ($txHash === $this->hash1) {
                    return new ChainTransactionData($txHash, 4613, $this->w1, $this->vault, WeiAmount::fromWei($this->wei1), 30030, '0x'.str_repeat('d', 64), true, 16, 'rpc');
                }
                if ($txHash === $this->hash2) {
                    return new ChainTransactionData($txHash, 4613, $this->w2, $this->vault, WeiAmount::fromWei($this->wei2), 30031, '0x'.str_repeat('e', 64), true, 16, 'rpc');
                }

                return null;
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('f', 64);
            }
        });

        // Activate both loans via verified collateral deposits to segregated vault.
        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->postJson("/api/v1/loans/{$loan1Id}/collateral-hash", ['tx_hash' => $colHash1])
            ->assertOk()
            ->assertJsonPath('loan.status', 'active')
            ->assertJsonPath('loan.collateral_position.status', 'locked');

        // Replaying colHash1 onto Loan #2 is blocked by cross-loan anti-hijack guard!
        $this->app['auth']->forgetGuards();
        $this->withToken($token2)
            ->postJson("/api/v1/loans/{$loan2Id}/collateral-hash", ['tx_hash' => $colHash1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tx_hash']);

        $this->withToken($token2)
            ->postJson("/api/v1/loans/{$loan2Id}/collateral-hash", ['tx_hash' => $colHash2])
            ->assertOk()
            ->assertJsonPath('loan.status', 'active');

        // 4. Loan #1 repays in full -> collateral unlocked & released.
        $interest1 = (int) bcdiv(bcdiv(bcmul('1200000', '1800', 0), '10000', 0), '365', 0); // 1 day min interest
        $totalPayoff1 = 1200000 + $interest1;

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->postJson("/api/v1/loans/{$loan1Id}/repay", [
                'amount_ngn_kobo' => $totalPayoff1,
                'idempotency_key' => 'repay-loan1-full',
            ])
            ->assertOk()
            ->assertJsonPath('repayment.loan.status', 'repaid')
            ->assertJsonPath('repayment.loan.collateral_position.status', 'released');

        // 5. Loan #2 Margin Call -> Price drops from 15,000 to 9,000 (LTV ~66.6% >= 65% margin call!).
        MarketTrade::query()->delete();
        $this->seedHealthyMarketTrades($borrower1, $borrower2, 9000, 4);
        $this->app->make(MarketDataService::class)->invalidateAndRefresh();

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/lending/evaluate-health')
            ->assertOk()
            ->assertJsonPath('margin_calls', 1)
            ->assertJsonPath('liquidations_triggered', 0);

        $this->assertDatabaseHas(RiskAlert::class, ['alert_type' => 'loan_margin_call']);

        // 6. Loan #2 Liquidation Trigger -> Price drops further to 7,500 (LTV ~80% >= 75% liquidation!).
        MarketTrade::query()->delete();
        $this->seedHealthyMarketTrades($borrower1, $borrower2, 7500, 4);
        $this->app->make(MarketDataService::class)->invalidateAndRefresh();

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/lending/evaluate-health')
            ->assertOk()
            ->assertJsonPath('liquidations_triggered', 1);

        $liqEvent = LiquidationEvent::query()->where('loan_id', $loan2Id)->firstOrFail();
        $this->assertSame('pending_approval', $liqEvent->status);

        // Staff approves liquidation -> settles principal + interest + 5% penalty and preserves VERY surplus!
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/lending/liquidations/{$liqEvent->id}/approve", [
                'reason' => 'Risk committee approved liquidation after 75% LTV breach',
                'idempotency_key' => 'liq-approve-2',
            ])
            ->assertOk()
            ->assertJsonPath('liquidation.status', 'executed')
            ->assertJsonPath('liquidation.loan.status', 'liquidated')
            ->assertJsonPath('liquidation.collateral_position.status', 'liquidated');

        $liqEvent->refresh();
        $this->assertGreaterThan(0, (int) $liqEvent->penalty_kobo);
        $this->assertGreaterThan(0, (int) $liqEvent->surplus_very_wei);
        $this->assertDatabaseHas(AdminAuditLog::class, ['action' => 'loan.liquidated']);

        // 7. Full reconciliation confirms 0 discrepancy across Earn & Lending ledgers!
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/lending/reconcile')
            ->assertOk()
            ->assertJsonPath('reconciled', true);

        $this->assertGreaterThan(0, (int) LedgerAccount::query()->where('code', 'loans_interest_revenue_ngn')->value('balance_base_units'));
        $this->assertGreaterThan(0, (int) LedgerAccount::query()->where('code', 'loans_fee_revenue_ngn')->value('balance_base_units'));
    }

    private function seedHealthyMarketTrades(User $seller, User $buyer, int $priceKobo, int $count): void
    {
        $method = PaymentMethod::query()->where('code', 'ngn_bank_transfer')->firstOrFail();
        $payout = UserPayoutAccount::query()->firstOrCreate(
            ['user_id' => $seller->id, 'account_number' => '0123456789'],
            [
                'payment_method_id' => $method->id,
                'bank_code' => '058',
                'bank_name' => 'GTBank',
                'account_name' => 'Okafor Emeka',
                'kyc_name_match_score' => 100,
                'kyc_name_matched' => true,
                'is_verified' => true,
                'is_active' => true,
            ],
        );
        $ad = P2PAdvertisement::query()->firstOrCreate(
            ['user_id' => $seller->id, 'side' => AdSide::Sell],
            [
                'payment_method_id' => $method->id,
                'price_kobo_per_very' => $priceKobo,
                'min_order_wei' => '1000000000000000000',
                'max_order_wei' => '100000000000000000000',
                'total_quantity_wei' => '500000000000000000000',
                'available_quantity_wei' => '500000000000000000000',
                'status' => 'active',
            ],
        );

        for ($i = 0; $i < $count; $i++) {
            $order = P2POrder::query()->create([
                'reference' => 'P2P-LND-'.strtoupper(substr(md5($priceKobo.'-'.$i.'-'.uniqid()), 0, 8)),
                'advertisement_id' => $ad->id,
                'maker_id' => $seller->id,
                'taker_id' => $buyer->id,
                'very_seller_id' => $seller->id,
                'very_buyer_id' => $buyer->id,
                'seller_linked_address' => strtolower($seller->activeWallet->address),
                'buyer_destination_address' => strtolower($buyer->activeWallet->address),
                'payout_account_id' => $payout->id,
                'escrow_address' => strtolower((string) config('venance.escrow.shared_address')),
                'price_kobo_per_very' => $priceKobo,
                'base_very_amount_wei' => '10000000000000000000',
                'unique_suffix_wei' => (string) random_int(100, 99999),
                'expected_deposit_wei' => '10000000000000'.random_int(10000, 99999),
                'fiat_amount_kobo' => $priceKobo * 10,
                'fee_wei' => '0',
                'status' => OrderStatus::Completed,
                'deposit_deadline_at' => now()->addMinutes(15),
                'completed_at' => now()->subMinutes(5),
            ]);

            MarketTrade::query()->create([
                'order_id' => $order->id,
                'asset_code' => 'VERY',
                'fiat_currency' => 'NGN',
                'price_kobo_per_very' => $priceKobo,
                'volume_wei' => '10000000000000000000',
                'fiat_amount_kobo' => $priceKobo * 10,
                'is_valid_for_index' => true,
                'executed_at' => now()->subMinutes(5),
            ]);
        }
    }

    private function createCustomer(string $phone, string $first, string $last, string $walletAddress, int $kycTier): User
    {
        $user = User::query()->create([
            'phone' => $phone,
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'kyc_tier' => $kycTier,
            'phone_verified_at' => now(),
        ]);

        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => $first,
            'last_name' => $last,
            'country_code' => 'NG',
        ]);

        $network = BlockchainNetwork::query()->where('chain_id', 4613)->firstOrFail();

        UserWalletAddress::query()->create([
            'user_id' => $user->id,
            'network_id' => $network->id,
            'address' => strtolower($walletAddress),
            'active_address_lock' => strtolower($walletAddress),
            'is_primary' => true,
            'is_active' => true,
        ]);

        return $user->load('activeWallet', 'profile');
    }

    private function createVerifiedPayout(User $user, string $accountName): UserPayoutAccount
    {
        $method = PaymentMethod::query()->where('code', 'ngn_bank_transfer')->firstOrFail();

        return UserPayoutAccount::query()->create([
            'user_id' => $user->id,
            'payment_method_id' => $method->id,
            'bank_code' => '058',
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
            'account_name' => $accountName,
            'kyc_name_match_score' => 100,
            'kyc_name_matched' => true,
            'is_verified' => true,
            'is_active' => true,
        ]);
    }

    private function createStaff(string $name, string $email, StaffRole $role): StaffUser
    {
        return StaffUser::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => 'StrongPass!123',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
