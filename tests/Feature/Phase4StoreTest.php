<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\Store\Contracts\StoreProviderInterface;
use App\Domains\Store\DTOs\ProviderPurchaseResult;
use App\Domains\Store\DTOs\StoreAvailabilityResult;
use App\Domains\Store\Jobs\ReconcileStoreOrdersJob;
use App\Domains\Store\Models\ProviderTransaction;
use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Models\StoreProduct;
use App\Domains\Store\Services\StoreOrderService;
use App\Domains\Swaps\Models\LiquiditySource;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase4StoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_disabled_by_default_editable_config_ngn_checkout_and_reconciliation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $customer = $this->createCustomer('+2348070000001', 'Ngozi', 'Umeh', '0x1212121212121212121212121212121212121212', 2);
        $lowKyc = $this->createCustomer('+2348070000002', 'Musa', 'Aliyu', '0x2323232323232323232323232323232323232323', 0);

        $admin = $this->createStaff('Store Admin', 'store-admin@venance.ng', StaffRole::Admin);
        $finance = $this->createStaff('Store Finance', 'store-finance@venance.ng', StaffRole::FinanceOperator);

        $customerToken = $customer->createToken('customer-api', ['customer'])->plainTextToken;
        $lowKycToken = $lowKyc->createToken('customer-api', ['customer'])->plainTextToken;
        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;
        $financeToken = $finance->createToken('staff-api', ['staff'])->plainTextToken;

        $this->getJson('/api/v1/store/products')
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonCount(5, 'products');

        $mtnAirtime = StoreProduct::query()->where('code', 'ng_mtn_airtime')->firstOrFail();

        // 1. Store disabled by default -> 503.
        $this->withToken($customerToken)
            ->postJson('/api/v1/store/orders', [
                'product_id' => $mtnAirtime->id,
                'denomination_kobo' => 100000, // ₦1,000
                'payment_method' => 'ngn',
                'recipient_identifier' => '08031234567',
                'idempotency_key' => 'str-disabled-1',
            ])
            ->assertStatus(503);

        // 2. Non-admin cannot edit store config; admin enables with editable defaults & audit trail.
        $this->app['auth']->forgetGuards();
        $this->withToken($financeToken)
            ->patchJson('/api/v1/admin/store/config', [
                'enabled' => true,
                'reason' => 'Unauthorized config change',
            ])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->patchJson('/api/v1/admin/store/config', [
                'enabled' => true,
                'fee_bps' => 150,
                'min_kyc_tier' => 1,
                'payment_ttl_minutes' => 15,
                'max_order_kobo' => 10000000,
                'reason' => 'Enable verified Nigerian VAS store sandbox',
            ])
            ->assertOk()
            ->assertJsonPath('config.enabled', true)
            ->assertJsonPath('config.fee_bps', 150);

        $this->assertDatabaseHas(AdminAuditLog::class, [
            'action' => 'store.config_updated',
            'target_id' => 'store',
        ]);

        // 3. Low KYC tier blocked (403).
        $this->app['auth']->forgetGuards();
        $this->withToken($lowKycToken)
            ->postJson('/api/v1/store/orders', [
                'product_id' => $mtnAirtime->id,
                'denomination_kobo' => 100000,
                'payment_method' => 'ngn',
                'recipient_identifier' => '08031234567',
                'idempotency_key' => 'str-kyc-1',
            ])
            ->assertForbidden();

        // 4. Fund Store VAS NGN Float via Finance operator.
        $this->app['auth']->forgetGuards();
        $this->withToken($financeToken)
            ->postJson('/api/v1/admin/store/float/adjust', [
                'operation' => 'deposit',
                'amount_kobo' => 2000000, // ₦20,000
                'reason' => 'Initial VAS aggregator float deposit',
                'idempotency_key' => 'float-dep-1',
            ])
            ->assertOk()
            ->assertJsonPath('balance_kobo', '2000000');

        // 5. Customer creates NGN order (₦1,000 + 1.50% = 101,500 kobo) and pays idempotently.
        $this->app['auth']->forgetGuards();
        $orderRes = $this->withToken($customerToken)
            ->postJson('/api/v1/store/orders', [
                'product_id' => $mtnAirtime->id,
                'denomination_kobo' => 100000,
                'payment_method' => 'ngn',
                'recipient_identifier' => '08031234567',
                'idempotency_key' => 'str-ngn-order-1',
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'payment_pending')
            ->assertJsonPath('order.subtotal_kobo', 100000)
            ->assertJsonPath('order.fee_kobo', 1500)
            ->assertJsonPath('order.total_ngn_kobo', 101500);

        $orderId = $orderRes->json('order.id');

        // Idempotent replay of order creation returns same order.
        $this->withToken($customerToken)
            ->postJson('/api/v1/store/orders', [
                'product_id' => $mtnAirtime->id,
                'denomination_kobo' => 100000,
                'payment_method' => 'ngn',
                'recipient_identifier' => '08031234567',
                'idempotency_key' => 'str-ngn-order-1',
            ])
            ->assertCreated()
            ->assertJsonPath('order.id', $orderId);

        $payRes = $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$orderId}/pay-ngn", [
                'idempotency_key' => 'str-ngn-pay-1',
                'payment_reference' => 'NGN-REF-1001',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'fulfilled')
            ->assertJsonPath('order.receipt_payload.total_ngn_kobo', 101500);

        $this->assertNotNull($payRes->json('order.provider_reference'));

        // Idempotent replay of pay-ngn never double-purchases or double-posts.
        $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$orderId}/pay-ngn", [
                'idempotency_key' => 'str-ngn-pay-1',
                'payment_reference' => 'NGN-REF-1001',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'fulfilled');

        $this->assertSame(1, ProviderTransaction::query()->where('order_id', $orderId)->count());
        $this->assertSame('1500', explode('.', (string) LedgerAccount::query()->where('code', 'store_fee_revenue_ngn')->value('balance_base_units'), 2)[0]);
        $this->assertSame('1900000', explode('.', (string) LedgerAccount::query()->where('code', 'store_provider_float_ngn')->value('balance_base_units'), 2)[0]);

        $this->withToken($customerToken)
            ->getJson('/api/v1/store/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->app['auth']->forgetGuards();
        $this->withToken($financeToken)
            ->postJson('/api/v1/admin/store/reconcile')
            ->assertOk()
            ->assertJsonPath('reconciled', true);
    }

    public function test_very_escrow_store_checkout_with_anti_hijacking_and_rpc_verification(): void
    {
        $this->seed(DatabaseSeeder::class);

        $wallet = '0x5555555555555555555555555555555555555555';
        $customer = $this->createCustomer('+2348070000003', 'Ada', 'Obi', $wallet, 2);
        $admin = $this->createStaff('Store Admin', 'store-very@venance.ng', StaffRole::Admin);

        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;
        $customerToken = $customer->createToken('customer-api', ['customer'])->plainTextToken;

        $this->withToken($adminToken)->patchJson('/api/v1/admin/store/config', [
            'enabled' => true,
            'reason' => 'Enable store for VERY checkout test',
        ])->assertOk();

        $this->withToken($adminToken)->postJson('/api/v1/admin/store/float/adjust', [
            'operation' => 'deposit',
            'amount_kobo' => 5000000,
            'reason' => 'Fund VAS float for gift cards',
            'idempotency_key' => 'float-very-test-1',
        ])->assertOk();

        // Provide indicative VERY/NGN rate via swap source (1 VERY = 15,000 kobo).
        LiquiditySource::query()
            ->where('code', 'platform_inventory_ngn')
            ->update(['indicative_rate_kobo_per_very' => 15000]);

        $giftCard = StoreProduct::query()->where('code', 'gift_card_apple_ng_5000')->firstOrFail();

        $this->app['auth']->forgetGuards();
        $orderRes = $this->withToken($customerToken)
            ->postJson('/api/v1/store/orders', [
                'product_id' => $giftCard->id,
                'denomination_kobo' => 500000, // ₦5,000 + 75 fee = 507,500 kobo
                'payment_method' => 'very_escrow',
                'recipient_identifier' => 'ada.obi@example.com',
                'idempotency_key' => 'str-very-gift-1',
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'payment_pending')
            ->assertJsonPath('order.sender_linked_address', $wallet);

        $orderId = $orderRes->json('order.id');
        $expectedWei = $orderRes->json('order.expected_very_deposit_wei');
        $escrowAddress = $orderRes->json('order.escrow_address');

        // Bind controllable VeryChain JSON-RPC double before first deposit-hash route resolution.
        $wrongSenderHash = '0x2222222222222222222222222222222222222222222222222222222222222222';
        $validHash = '0x3333333333333333333333333333333333333333333333333333333333333333';

        $this->app->instance(BlockchainGatewayInterface::class, new class($wrongSenderHash, $validHash, $wallet, $escrowAddress, $expectedWei) implements BlockchainGatewayInterface {
            public function __construct(
                private readonly string $wrongSenderHash,
                private readonly string $validHash,
                private readonly string $wallet,
                private readonly string $escrowAddress,
                private readonly string $expectedWei,
            ) {
            }

            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 10050;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::zero(), 10050, 'rpc');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                if ($txHash === $this->wrongSenderHash) {
                    return new ChainTransactionData($txHash, 4613, '0x9999999999999999999999999999999999999999', $this->escrowAddress, WeiAmount::fromWei($this->expectedWei), 10030, '0x'.str_repeat('a', 64), true, 20, 'rpc');
                }

                if ($txHash === $this->validHash) {
                    return new ChainTransactionData($txHash, 4613, $this->wallet, $this->escrowAddress, WeiAmount::fromWei($this->expectedWei), 10035, '0x'.str_repeat('b', 64), true, 15, 'rpc');
                }

                return null;
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('c', 64);
            }
        });

        // Also seed a P2P escrow deposit using another tx_hash to verify cross-domain tx_hash hijacking is blocked.
        $hijackedHash = '0x1111111111111111111111111111111111111111111111111111111111111111';
        $method = PaymentMethod::query()->where('code', 'ngn_bank_transfer')->firstOrFail();
        $payout = UserPayoutAccount::query()->create([
            'user_id' => $customer->id,
            'payment_method_id' => $method->id,
            'bank_code' => '058',
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
            'account_name' => 'Obi Ada',
            'kyc_name_match_score' => 100,
            'kyc_name_matched' => true,
            'is_verified' => true,
            'is_active' => true,
        ]);
        $ad = P2PAdvertisement::query()->create([
            'user_id' => $customer->id,
            'side' => AdSide::Sell,
            'payment_method_id' => $method->id,
            'price_kobo_per_very' => 15000,
            'min_order_wei' => '1000000000000000000',
            'max_order_wei' => '100000000000000000000',
            'total_quantity_wei' => '100000000000000000000',
            'available_quantity_wei' => '100000000000000000000',
            'status' => 'active',
        ]);
        $p2pOrder = P2POrder::query()->create([
            'reference' => 'P2P-COLLIDE-1',
            'advertisement_id' => $ad->id,
            'maker_id' => $customer->id,
            'taker_id' => $customer->id,
            'very_seller_id' => $customer->id,
            'very_buyer_id' => $customer->id,
            'seller_linked_address' => $wallet,
            'buyer_destination_address' => $wallet,
            'payout_account_id' => $payout->id,
            'escrow_address' => $escrowAddress,
            'price_kobo_per_very' => 15000,
            'base_very_amount_wei' => '10000000000000000000',
            'unique_suffix_wei' => '777',
            'expected_deposit_wei' => '10000000000000000777',
            'fiat_amount_kobo' => 150000,
            'fee_wei' => '0',
            'status' => OrderStatus::Completed,
            'deposit_deadline_at' => now()->addMinutes(15),
        ]);
        EscrowDeposit::query()->create([
            'order_id' => $p2pOrder->id,
            'tx_hash' => $hijackedHash,
            'from_address' => $wallet,
            'to_address' => $escrowAddress,
            'amount_wei' => '10000000000000000777',
            'status' => 'confirmed',
        ]);

        // Hijack attempt fails with 422 and logs RiskAlert.
        $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$orderId}/deposit-hash", [
                'tx_hash' => $hijackedHash,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tx_hash']);

        $this->assertDatabaseHas(RiskAlert::class, ['alert_type' => 'duplicate_tx_hash_attempt']);

        // Wrong sender rejected & flagged.
        $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$orderId}/deposit-hash", [
                'tx_hash' => $wrongSenderHash,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.tx_hash.0', 'Deposit sender address does not match your linked VeryChain wallet.');

        $this->assertDatabaseHas(RiskAlert::class, ['alert_type' => 'store_wrong_sender_deposit']);

        // Valid verified tx_hash credits order, unlocks unique suffix, fulfils gift card, and generates receipt.
        $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$orderId}/deposit-hash", [
                'tx_hash' => $validHash,
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'fulfilled')
            ->assertJsonPath('order.open_expected_deposit_lock', null);

        $this->assertNotNull(StoreOrder::query()->findOrFail($orderId)->receipt_payload['provider_receipt']['voucher_or_token']);
        $this->assertGreaterThan(0, (int) LedgerAccount::query()->where('code', 'store_fee_revenue_very')->value('balance_base_units'));
    }

    public function test_timeout_requery_duplicate_webhook_failure_refund_and_expiry_job(): void
    {
        $this->seed(DatabaseSeeder::class);

        $customer = $this->createCustomer('+2348070000004', 'Kemi', 'Ogunleye', '0x7777777777777777777777777777777777777777', 2);
        $admin = $this->createStaff('Store Ops', 'store-ops@venance.ng', StaffRole::Admin);

        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;
        $customerToken = $customer->createToken('customer-api', ['customer'])->plainTextToken;

        $this->withToken($adminToken)->patchJson('/api/v1/admin/store/config', [
            'enabled' => true,
            'payment_ttl_minutes' => 10,
            'reason' => 'Enable store for resilience tests',
        ])->assertOk();

        $this->withToken($adminToken)->postJson('/api/v1/admin/store/float/adjust', [
            'operation' => 'deposit',
            'amount_kobo' => 5000000,
            'reason' => 'Fund VAS float',
            'idempotency_key' => 'float-res-1',
        ])->assertOk();

        $fakeProvider = new class implements StoreProviderInterface {
            public int $purchaseCalls = 0;

            public string $nextPurchaseStatus = 'timeout';

            public string $nextQueryStatus = 'succeeded';

            public function checkAvailability(StoreProduct $product, int $denominationKobo): StoreAvailabilityResult
            {
                return new StoreAvailabilityResult(true, $denominationKobo);
            }

            public function purchase(StoreOrder $order, StoreProduct $product, string $requestReference): ProviderPurchaseResult
            {
                $this->purchaseCalls++;

                return new ProviderPurchaseResult(
                    status: $this->nextPurchaseStatus,
                    providerTransactionId: $this->nextPurchaseStatus === 'timeout' ? null : 'PRV-'.$this->purchaseCalls,
                    httpStatus: $this->nextPurchaseStatus === 'timeout' ? 504 : ($this->nextPurchaseStatus === 'failed' ? 400 : 200),
                    rawPayload: ['attempt' => $this->purchaseCalls, 'status' => $this->nextPurchaseStatus],
                    errorMessage: $this->nextPurchaseStatus === 'failed' ? 'Recipient rejected topup' : 'Gateway timeout',
                    receiptData: $this->nextPurchaseStatus === 'succeeded' ? ['ok' => true] : null,
                );
            }

            public function queryTransaction(ProviderTransaction $transaction, StoreOrder $order): ProviderPurchaseResult
            {
                return new ProviderPurchaseResult(
                    status: $this->nextQueryStatus,
                    providerTransactionId: 'PRV-REQUERY-1',
                    httpStatus: 200,
                    rawPayload: ['requery_status' => $this->nextQueryStatus],
                    errorMessage: $this->nextQueryStatus === 'failed' ? 'Confirmed failure on requery' : null,
                    receiptData: $this->nextQueryStatus === 'succeeded' ? ['requeried' => true] : null,
                );
            }
        };

        $this->app->instance(StoreProviderInterface::class, $fakeProvider);

        $dataProduct = StoreProduct::query()->where('code', 'ng_mtn_data_1500mb')->firstOrFail();

        // 1. Timeout scenario: pay_ngn leaves order in `processing`, NEVER double-purchases on retry, and resolves on requery.
        $this->app['auth']->forgetGuards();
        $order1 = $this->withToken($customerToken)
            ->postJson('/api/v1/store/orders', [
                'product_id' => $dataProduct->id,
                'denomination_kobo' => 150000,
                'payment_method' => 'ngn',
                'recipient_identifier' => '08035554444',
                'idempotency_key' => 'str-timeout-1',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$order1}/pay-ngn", [
                'idempotency_key' => 'pay-timeout-1',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'processing');

        $this->assertSame(1, $fakeProvider->purchaseCalls);

        // Admin runs requery -> resolves via queryTransaction without calling purchase() again!
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/store/orders/{$order1}/requery")
            ->assertOk()
            ->assertJsonPath('order.status', 'fulfilled');

        $this->assertSame(1, $fakeProvider->purchaseCalls);

        // Duplicate HMAC-signed webhook callback is strictly idempotent.
        $txRef = ProviderTransaction::query()->where('order_id', $order1)->value('request_reference');
        $webhookPayload = json_encode([
            'request_reference' => $txRef,
            'provider_transaction_id' => 'PRV-REQUERY-1',
            'status' => 'delivered',
        ], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $webhookPayload, (string) config('venance.store.webhook_secret'));

        $this->withHeaders([
            'X-Store-Webhook-Signature' => $sig,
            'Content-Type' => 'application/json',
        ])->postJson('/api/v1/webhooks/store/vtpass', json_decode($webhookPayload, true))
            ->assertOk()
            ->assertJsonPath('order.status', 'fulfilled');

        // 2. Failed provider delivery accrues refund liability -> staff processes refund -> balanced ledger!
        $fakeProvider->nextPurchaseStatus = 'failed';
        $this->app['auth']->forgetGuards();
        $order2 = $this->withToken($customerToken)
            ->postJson('/api/v1/store/orders', [
                'product_id' => $dataProduct->id,
                'denomination_kobo' => 150000,
                'payment_method' => 'ngn',
                'recipient_identifier' => '08036667777',
                'idempotency_key' => 'str-fail-1',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$order2}/pay-ngn", [
                'idempotency_key' => 'pay-fail-1',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'refund_pending');

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/store/orders/{$order2}/refund", [
                'reason' => 'Refund customer after confirmed VAS provider failure',
                'idempotency_key' => 'refund-exec-1',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'refunded');

        $this->assertDatabaseHas(AdminAuditLog::class, [
            'action' => 'store.order_refunded',
            'target_id' => (string) $order2,
        ]);

        // 3. Expired unpaid order cleaned up by ReconcileStoreOrdersJob.
        $this->app['auth']->forgetGuards();
        $order3 = $this->withToken($customerToken)
            ->postJson('/api/v1/store/orders', [
                'product_id' => $dataProduct->id,
                'denomination_kobo' => 150000,
                'payment_method' => 'ngn',
                'recipient_identifier' => '08038889999',
                'idempotency_key' => 'str-exp-1',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->travel(12)->minutes();
        (new ReconcileStoreOrdersJob())->handle($this->app->make(StoreOrderService::class));

        $this->assertSame('failed', StoreOrder::query()->findOrFail($order3)->status);

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/store/reconcile')
            ->assertOk()
            ->assertJsonPath('reconciled', true);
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
