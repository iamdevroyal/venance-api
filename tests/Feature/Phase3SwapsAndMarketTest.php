<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\MarketData\Models\MarketTrade;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\Swaps\Jobs\ExpireSwapQuotesJob;
use App\Domains\Swaps\Models\LiquiditySource;
use App\Domains\Swaps\Models\SwapQuote;
use App\Domains\Swaps\Services\SwapService;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase3SwapsAndMarketTest extends TestCase
{
    use RefreshDatabase;

    public function test_swaps_disabled_by_default_editable_config_execution_and_reconciliation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $customer = $this->createCustomer('+2348060000001', 'Chidi', 'Okafor', '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 2);
        $lowKycCustomer = $this->createCustomer('+2348060000002', 'Bisi', 'Ojo', '0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 0);

        $payout = $this->createVerifiedPayout($customer, 'Okafor Chidi');

        $admin = $this->createStaff('Admin Ops', 'admin-swaps@venance.ng', StaffRole::Admin);
        $finance = $this->createStaff('Finance Ops', 'finance-swaps@venance.ng', StaffRole::FinanceOperator);

        $customerToken = $customer->createToken('customer-api', ['customer'])->plainTextToken;
        $lowKycToken = $lowKycCustomer->createToken('customer-api', ['customer'])->plainTextToken;
        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;
        $financeToken = $finance->createToken('staff-api', ['staff'])->plainTextToken;

        // 1. Swaps disabled by default (503).
        $this->withToken($customerToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'NGN',
                'input_amount_base_units' => '10000000000000000000',
            ])
            ->assertStatus(503);

        // 2. Non-admin finance operator cannot update swap config, while admin can and creates audit trail.
        $this->app['auth']->forgetGuards();
        $this->withToken($financeToken)
            ->patchJson('/api/v1/admin/swaps/config', [
                'enabled' => true,
                'reason' => 'Unauthorized attempt',
            ])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->patchJson('/api/v1/admin/swaps/config', [
                'enabled' => true,
                'quote_ttl_seconds' => 45,
                'fee_bps' => 50,
                'min_kyc_tier' => 1,
                'min_very_wei' => '1000000000000000000',
                'max_very_wei' => '5000000000000000000000',
                'max_deviation_bps' => 500,
                'reason' => 'Enable verified platform inventory swaps',
            ])
            ->assertOk()
            ->assertJsonPath('config.enabled', true)
            ->assertJsonPath('config.quote_ttl_seconds', 45)
            ->assertJsonPath('config.fee_bps', 50);

        $this->assertDatabaseHas(AdminAuditLog::class, [
            'action' => 'swaps.config_updated',
            'target_id' => 'swaps',
        ]);

        // 3. Low KYC tier blocked (403); USDT and out-of-bounds blocked (422).
        $this->app['auth']->forgetGuards();
        $this->withToken($lowKycToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'NGN',
                'input_amount_base_units' => '2000000000000000000',
            ])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($customerToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'USDT',
                'input_amount_base_units' => '2000000000000000000',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['pair']);

        // 4. Finance funds NGN & VERY platform inventory with balanced ledger entries.
        $ngnSource = LiquiditySource::query()->where('code', 'platform_inventory_ngn')->firstOrFail();
        $verySource = LiquiditySource::query()->where('code', 'platform_inventory_very')->firstOrFail();

        $this->app['auth']->forgetGuards();
        $this->withToken($financeToken)
            ->postJson("/api/v1/admin/swaps/liquidity/{$ngnSource->id}/adjust", [
                'operation' => 'deposit',
                'amount_base_units' => '10000000', // 100,000 NGN
                'indicative_rate_kobo_per_very' => 15000,
                'reason' => 'Initial NGN desk liquidity funding',
                'idempotency_key' => 'fund-ngn-1',
            ])
            ->assertOk()
            ->assertJsonPath('source.available_balance_base_units', '10000000')
            ->assertJsonPath('source.indicative_rate_kobo_per_very', 15000);

        $this->withToken($financeToken)
            ->postJson("/api/v1/admin/swaps/liquidity/{$verySource->id}/adjust", [
                'operation' => 'deposit',
                'amount_base_units' => '500000000000000000000', // 500 VERY
                'indicative_rate_kobo_per_very' => 15000,
                'reason' => 'Initial VERY desk liquidity funding',
                'idempotency_key' => 'fund-very-1',
            ])
            ->assertOk()
            ->assertJsonPath('source.available_balance_base_units', '500000000000000000000');

        // 5. Quote below min_very_wei fails.
        $this->app['auth']->forgetGuards();
        $this->withToken($customerToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'NGN',
                'input_amount_base_units' => '500000000000000000', // 0.5 VERY
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['input_amount_base_units']);

        // 6. Request VERY -> NGN quote for 10 VERY (gross = 150000 kobo, fee = 750 kobo, net = 149250 kobo).
        $quoteRes = $this->withToken($customerToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'NGN',
                'input_amount_base_units' => '10000000000000000000',
            ])
            ->assertCreated()
            ->assertJsonPath('quote.gross_output_base_units', '150000')
            ->assertJsonPath('quote.fee_base_units', '750')
            ->assertJsonPath('quote.net_output_base_units', '149250')
            ->assertJsonPath('quote.status', 'active');

        $quoteId = $quoteRes->json('quote.id');

        $ngnSource->refresh();
        $this->assertSame('9850750', explode('.', (string) $ngnSource->available_balance_base_units, 2)[0]);
        $this->assertSame('149250', explode('.', (string) $ngnSource->reserved_balance_base_units, 2)[0]);

        // 7. Execute VERY -> NGN requires KYC-matched payout account, succeeds, and is idempotent.
        $this->withToken($customerToken)
            ->postJson("/api/v1/swaps/quotes/{$quoteId}/execute", [
                'idempotency_key' => 'exec-very-ngn-1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payout_account_id']);

        $execRes = $this->withToken($customerToken)
            ->postJson("/api/v1/swaps/quotes/{$quoteId}/execute", [
                'idempotency_key' => 'exec-very-ngn-1',
                'payout_account_id' => $payout->id,
            ])
            ->assertOk()
            ->assertJsonPath('execution.status', 'completed')
            ->assertJsonPath('execution.quote.status', 'executed');

        $execId = $execRes->json('execution.id');

        // Idempotent replay returns exact same execution without double-spending.
        $this->withToken($customerToken)
            ->postJson("/api/v1/swaps/quotes/{$quoteId}/execute", [
                'idempotency_key' => 'exec-very-ngn-1',
                'payout_account_id' => $payout->id,
            ])
            ->assertOk()
            ->assertJsonPath('execution.id', $execId);

        $this->assertSame('750', explode('.', (string) LedgerAccount::query()->where('code', 'swap_fee_revenue_ngn')->value('balance_base_units'), 2)[0]);

        // 8. Execute NGN -> VERY quote (150,000 kobo -> 10 VERY gross, 0.05 VERY fee, 9.95 VERY net).
        $buyQuoteId = $this->withToken($customerToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'NGN',
                'to_asset' => 'VERY',
                'input_amount_base_units' => '150000',
            ])
            ->assertCreated()
            ->assertJsonPath('quote.gross_output_base_units', '10000000000000000000')
            ->assertJsonPath('quote.fee_base_units', '50000000000000000')
            ->assertJsonPath('quote.net_output_base_units', '9950000000000000000')
            ->json('quote.id');

        $this->withToken($customerToken)
            ->postJson("/api/v1/swaps/quotes/{$buyQuoteId}/execute", [
                'idempotency_key' => 'exec-ngn-very-1',
                'destination_address' => '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            ])
            ->assertOk()
            ->assertJsonPath('execution.status', 'completed')
            ->assertJsonPath('execution.destination_address', '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');

        $this->withToken($customerToken)
            ->getJson('/api/v1/swaps/executions')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // 9. Ledger reconciliation across both inventory assets must pass to 0 delta.
        $this->app['auth']->forgetGuards();
        $this->withToken($financeToken)
            ->postJson('/api/v1/admin/swaps/reconcile')
            ->assertOk()
            ->assertJsonPath('reconciled', true)
            ->assertJsonPath('assets.VERY.reconciled', true)
            ->assertJsonPath('assets.NGN.reconciled', true)
            ->assertJsonPath('fee_revenue.NGN', '750')
            ->assertJsonPath('fee_revenue.VERY', '50000000000000000');
    }

    public function test_expired_quote_rejection_and_expiry_job_release_inventory(): void
    {
        $this->seed(DatabaseSeeder::class);

        $customer = $this->createCustomer('+2348060000003', 'Tayo', 'Balogun', '0xcccccccccccccccccccccccccccccccccccccccc', 1);
        $admin = $this->createStaff('Admin Expiry', 'admin-exp@venance.ng', StaffRole::Admin);

        $customerToken = $customer->createToken('customer-api', ['customer'])->plainTextToken;
        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;

        $this->withToken($adminToken)
            ->patchJson('/api/v1/admin/swaps/config', [
                'enabled' => true,
                'quote_ttl_seconds' => 10,
                'reason' => 'Short TTL test',
            ])
            ->assertOk();

        $ngnSource = LiquiditySource::query()->where('code', 'platform_inventory_ngn')->firstOrFail();
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/swaps/liquidity/{$ngnSource->id}/adjust", [
                'operation' => 'deposit',
                'amount_base_units' => '5000000',
                'indicative_rate_kobo_per_very' => 15000,
                'reason' => 'Fund NGN for expiry tests',
                'idempotency_key' => 'fund-exp-1',
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $quote1 = $this->withToken($customerToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'NGN',
                'input_amount_base_units' => '10000000000000000000',
            ])
            ->assertCreated()
            ->json('quote.id');

        $payout = $this->createVerifiedPayout($customer, 'Balogun Tayo');

        // Travel past expiry and execute -> must reject AND release reservation.
        $this->travel(15)->seconds();

        $this->withToken($customerToken)
            ->postJson("/api/v1/swaps/quotes/{$quote1}/execute", [
                'idempotency_key' => 'exec-expired-1',
                'payout_account_id' => $payout->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quote']);

        $ngnSource->refresh();
        $this->assertSame('5000000', explode('.', (string) $ngnSource->available_balance_base_units, 2)[0]);
        $this->assertSame('0', explode('.', (string) $ngnSource->reserved_balance_base_units, 2)[0]);
        $this->assertSame('expired', SwapQuote::query()->findOrFail($quote1)->status);

        // Request second quote and let scheduled job clean it up.
        $quote2 = $this->withToken($customerToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'NGN',
                'input_amount_base_units' => '10000000000000000000',
            ])
            ->assertCreated()
            ->json('quote.id');

        $this->travel(15)->seconds();
        (new ExpireSwapQuotesJob())->handle($this->app->make(SwapService::class));

        $ngnSource->refresh();
        $this->assertSame('5000000', explode('.', (string) $ngnSource->available_balance_base_units, 2)[0]);
        $this->assertSame('0', explode('.', (string) $ngnSource->reserved_balance_base_units, 2)[0]);
        $this->assertSame('expired', SwapQuote::query()->findOrFail($quote2)->status);
    }

    public function test_market_wash_trade_outlier_filtering_circuit_breaker_history_and_invalidation(): void
    {
        $this->seed(DatabaseSeeder::class);
        \App\Domains\MarketData\Models\MarketPriceSnapshot::query()->delete();

        $userA = $this->createCustomer('+2348060000004', 'Sade', 'Williams', '0xdddddddddddddddddddddddddddddddddddddddd', 2);
        $userB = $this->createCustomer('+2348060000005', 'Kelechi', 'Eze', '0xeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 2);
        $userC = $this->createCustomer('+2348060000006', 'Zainab', 'Bello', '0xffffffffffffffffffffffffffffffffffffffff', 2);

        $method = PaymentMethod::query()->where('code', 'ngn_bank_transfer')->firstOrFail();
        $payoutA = $this->createVerifiedPayout($userA, 'Williams Sade');
        $payoutB = $this->createVerifiedPayout($userB, 'Eze Kelechi');

        $ad = P2PAdvertisement::query()->create([
            'user_id' => $userA->id,
            'side' => AdSide::Sell,
            'payment_method_id' => $method->id,
            'price_kobo_per_very' => 15000,
            'min_order_wei' => '1000000000000000000',
            'max_order_wei' => '100000000000000000000',
            'total_quantity_wei' => '500000000000000000000',
            'available_quantity_wei' => '500000000000000000000',
            'status' => 'active',
        ]);

        // 5 healthy trades around 15,000 kobo/VERY (userA <-> userC)
        $healthyTradeIds = [];
        foreach ([15000, 15100, 14900, 15050, 15000] as $idx => $price) {
            $order = P2POrder::query()->create([
                'reference' => 'P2P-HEALTH-'.$idx,
                'advertisement_id' => $ad->id,
                'maker_id' => $userA->id,
                'taker_id' => $userC->id,
                'very_seller_id' => $userA->id,
                'very_buyer_id' => $userC->id,
                'seller_linked_address' => '0xdddddddddddddddddddddddddddddddddddddddd',
                'buyer_destination_address' => '0xffffffffffffffffffffffffffffffffffffffff',
                'payout_account_id' => $payoutA->id,
                'escrow_address' => '0x9999999999999999999999999999999999999999',
                'price_kobo_per_very' => $price,
                'base_very_amount_wei' => '10000000000000000000',
                'unique_suffix_wei' => (string) ($idx + 1),
                'expected_deposit_wei' => '1000000000000000000'.($idx + 1),
                'fiat_amount_kobo' => $price * 10,
                'fee_wei' => '0',
                'status' => OrderStatus::Completed,
                'deposit_deadline_at' => now()->addMinutes(30),
                'completed_at' => now()->subMinutes(10 - $idx),
            ]);

            $healthyTradeIds[] = MarketTrade::query()->create([
                'order_id' => $order->id,
                'asset_code' => 'VERY',
                'fiat_currency' => 'NGN',
                'price_kobo_per_very' => $price,
                'volume_wei' => '10000000000000000000',
                'fiat_amount_kobo' => $price * 10,
                'is_valid_for_index' => true,
                'executed_at' => now()->subMinutes(10 - $idx),
            ])->id;
        }

        // 1 anomalous statistical outlier (30,000 kobo/VERY)
        $outlierOrder = P2POrder::query()->create([
            'reference' => 'P2P-OUTLIER-1',
            'advertisement_id' => $ad->id,
            'maker_id' => $userB->id,
            'taker_id' => $userC->id,
            'very_seller_id' => $userB->id,
            'very_buyer_id' => $userC->id,
            'seller_linked_address' => '0xeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
            'buyer_destination_address' => '0xffffffffffffffffffffffffffffffffffffffff',
            'payout_account_id' => $payoutB->id,
            'escrow_address' => '0x9999999999999999999999999999999999999999',
            'price_kobo_per_very' => 30000,
            'base_very_amount_wei' => '10000000000000000000',
            'unique_suffix_wei' => '99',
            'expected_deposit_wei' => '10000000000000000099',
            'fiat_amount_kobo' => 300000,
            'fee_wei' => '0',
            'status' => OrderStatus::Completed,
            'deposit_deadline_at' => now()->addMinutes(30),
            'completed_at' => now()->subMinutes(4),
        ]);

        MarketTrade::query()->create([
            'order_id' => $outlierOrder->id,
            'asset_code' => 'VERY',
            'fiat_currency' => 'NGN',
            'price_kobo_per_very' => 30000,
            'volume_wei' => '10000000000000000000',
            'fiat_amount_kobo' => 300000,
            'is_valid_for_index' => true,
            'executed_at' => now()->subMinutes(4),
        ]);

        // 2 circular wash trades between userA and userB (A->B and B->A within 1 hour) at inflated 25,000
        $washOrder1 = P2POrder::query()->create([
            'reference' => 'P2P-WASH-1',
            'advertisement_id' => $ad->id,
            'maker_id' => $userA->id,
            'taker_id' => $userB->id,
            'very_seller_id' => $userA->id,
            'very_buyer_id' => $userB->id,
            'seller_linked_address' => '0xdddddddddddddddddddddddddddddddddddddddd',
            'buyer_destination_address' => '0xeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
            'payout_account_id' => $payoutA->id,
            'escrow_address' => '0x9999999999999999999999999999999999999999',
            'price_kobo_per_very' => 25000,
            'base_very_amount_wei' => '10000000000000000000',
            'unique_suffix_wei' => '101',
            'expected_deposit_wei' => '10000000000000000101',
            'fiat_amount_kobo' => 250000,
            'fee_wei' => '0',
            'status' => OrderStatus::Completed,
            'deposit_deadline_at' => now()->addMinutes(30),
            'completed_at' => now()->subMinutes(3),
        ]);
        $washOrder2 = P2POrder::query()->create([
            'reference' => 'P2P-WASH-2',
            'advertisement_id' => $ad->id,
            'maker_id' => $userA->id,
            'taker_id' => $userB->id,
            'very_seller_id' => $userB->id,
            'very_buyer_id' => $userA->id,
            'seller_linked_address' => '0xeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
            'buyer_destination_address' => '0xdddddddddddddddddddddddddddddddddddddddd',
            'payout_account_id' => $payoutB->id,
            'escrow_address' => '0x9999999999999999999999999999999999999999',
            'price_kobo_per_very' => 25000,
            'base_very_amount_wei' => '10000000000000000000',
            'unique_suffix_wei' => '102',
            'expected_deposit_wei' => '10000000000000000102',
            'fiat_amount_kobo' => 250000,
            'fee_wei' => '0',
            'status' => OrderStatus::Completed,
            'deposit_deadline_at' => now()->addMinutes(30),
            'completed_at' => now()->subMinutes(2),
        ]);

        MarketTrade::query()->create([
            'order_id' => $washOrder1->id,
            'asset_code' => 'VERY',
            'fiat_currency' => 'NGN',
            'price_kobo_per_very' => 25000,
            'volume_wei' => '10000000000000000000',
            'fiat_amount_kobo' => 250000,
            'is_valid_for_index' => true,
            'executed_at' => now()->subMinutes(3),
        ]);
        MarketTrade::query()->create([
            'order_id' => $washOrder2->id,
            'asset_code' => 'VERY',
            'fiat_currency' => 'NGN',
            'price_kobo_per_very' => 25000,
            'volume_wei' => '10000000000000000000',
            'fiat_amount_kobo' => 250000,
            'is_valid_for_index' => true,
            'executed_at' => now()->subMinutes(2),
        ]);

        // Public market indicators exclude circular wash trades & 30,000 outlier -> only 5 healthy trades remain!
        $this->getJson('/api/v1/market/indicators?window=24h')
            ->assertOk()
            ->assertJsonPath('trade_count', 5)
            ->assertJsonPath('median_price_kobo', 15000);

        $this->assertDatabaseHas(RiskAlert::class, ['alert_type' => 'wash_trade_suspected']);
        $this->assertDatabaseHas(RiskAlert::class, ['alert_type' => 'anomalous_price_outlier']);

        // Market history endpoint returns historical snapshots.
        $this->getJson('/api/v1/market/history?window=24h&limit=10')
            ->assertOk()
            ->assertJsonPath('window', '24h')
            ->assertJsonCount(1, 'snapshots');

        // Deviation circuit breaker rejects swap quotes > 500 bps off market median (18,000 vs 15,000 = 2000 bps).
        $admin = $this->createStaff('Admin Breaker', 'admin-brk@venance.ng', StaffRole::Admin);
        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;

        $this->withToken($adminToken)
            ->patchJson('/api/v1/admin/swaps/config', [
                'enabled' => true,
                'max_deviation_bps' => 500,
                'reason' => 'Enable swaps for breaker test',
            ])
            ->assertOk();

        $ngnSource = LiquiditySource::query()->where('code', 'platform_inventory_ngn')->firstOrFail();
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/swaps/liquidity/{$ngnSource->id}/adjust", [
                'operation' => 'deposit',
                'amount_base_units' => '5000000',
                'indicative_rate_kobo_per_very' => 18000, // 20% above 15,000 market median!
                'reason' => 'Set skewed rate to verify breaker',
                'idempotency_key' => 'fund-brk-1',
            ])
            ->assertOk();

        $userAToken = $userA->createToken('customer-api', ['customer'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($userAToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'NGN',
                'input_amount_base_units' => '10000000000000000000',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rate']);

        $this->assertDatabaseHas(RiskAlert::class, ['alert_type' => 'swap_rate_deviation_exceeded']);

        // Admin manually invalidates a trade and cache refreshes immediately.
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/market/trades/{$healthyTradeIds[0]}/invalidate", [
                'reason' => 'Staff compliance invalidation test',
            ])
            ->assertOk()
            ->assertJsonPath('trade.is_valid_for_index', false);

        $this->getJson('/api/v1/market/indicators?window=24h')
            ->assertOk()
            ->assertJsonPath('trade_count', 4);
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
