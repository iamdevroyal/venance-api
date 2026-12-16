<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\EarnLending\Jobs\MonitorCollateralHealthJob;
use App\Domains\EarnLending\Models\LendingPool;
use App\Domains\EarnLending\Models\LendingPosition;
use App\Domains\EarnLending\Services\CollateralLoanService;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\IdentityAccess\Services\TotpService;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\Store\Models\ProviderTransaction;
use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Models\StoreProduct;
use App\Domains\Swaps\Models\LiquiditySource;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TermiiSmsAndPaystackHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_probe_termii_sms_pin_lockout_and_staff_mfa_enrollment(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, config('sanctum.expiration'));

        // 1. Readiness health probe.
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', true)
            ->assertJsonPath('checks.cache', true)
            ->assertJsonPath('checks.segregated_custody', true);

        // 2. Termii SMS OTP dispatch hits Termii API with DND channel & international digits.
        Config::set('venance.auth.otp_driver', 'termii');
        Config::set('venance.auth.termii.base_url', 'https://api.ng.termii.com');
        Config::set('venance.auth.termii.api_key', 'live-test-termii-key');
        Config::set('venance.auth.termii.sender_id', 'Venance');
        Config::set('venance.auth.termii.channel', 'dnd');

        Http::fake([
            'https://api.ng.termii.com/api/sms/send' => Http::response([
                'code' => 'ok',
                'message_id' => 'trm-msg-123',
                'message' => 'Successfully Sent',
            ], 200),
        ]);

        $this->postJson('/api/v1/auth/otp/request', [
            'phone' => '08091234567',
            'purpose' => 'register',
        ])->assertAccepted();

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.ng.termii.com/api/sms/send'
                && $request['api_key'] === 'live-test-termii-key'
                && $request['to'] === '2348091234567'
                && $request['from'] === 'Venance'
                && $request['channel'] === 'dnd';
        });

        // 3. Per-phone PIN brute-force lockout after 5 wrong PINs.
        $customer = $this->createCustomer('+2348092223333', 'Tobi', 'Amusan', '0x1818181818181818181818181818181818181818', 2);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'phone' => '+2348092223333',
                'pin' => '999999',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', [
            'phone' => '+2348092223333',
            'pin' => '123456',
        ])->assertStatus(429);

        $this->assertDatabaseHas(RiskAlert::class, [
            'user_id' => $customer->id,
            'alert_type' => 'customer_pin_lockout',
        ]);

        // 4. Staff MFA enrollment + TOTP verification on subsequent login.
        $staff = StaffUser::query()->create([
            'name' => 'Security Admin',
            'email' => 'sec-mfa@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::Admin,
            'is_active' => true,
        ]);
        $staffToken = $staff->createToken('staff-api', ['staff'])->plainTextToken;

        $secret = $this->withToken($staffToken)
            ->postJson('/api/v1/admin/auth/mfa/setup')
            ->assertOk()
            ->json('secret');

        $totp = $this->app->make(TotpService::class)->generateCode($secret);

        $this->withToken($staffToken)
            ->postJson('/api/v1/admin/auth/mfa/confirm', ['totp_code' => $totp])
            ->assertOk()
            ->assertJsonPath('mfa_enabled', true);

        $this->assertDatabaseHas(AdminAuditLog::class, [
            'action' => 'staff.mfa_enabled',
            'target_id' => (string) $staff->id,
        ]);

        // Subsequent staff login without TOTP is rejected; valid TOTP succeeds.
        $this->postJson('/api/v1/admin/auth/login', [
            'email' => 'sec-mfa@venance.ng',
            'password' => 'StrongPass!123',
        ])->assertUnprocessable()->assertJsonValidationErrors(['totp_code']);

        $this->postJson('/api/v1/admin/auth/login', [
            'email' => 'sec-mfa@venance.ng',
            'password' => 'StrongPass!123',
            'totp_code' => $totp,
        ])->assertOk()->assertJsonPath('staff.mfa_enabled', true);
    }

    public function test_paystack_store_checkout_webhook_transfer_payout_and_onchain_reconciliation(): void
    {
        $this->seed(DatabaseSeeder::class);

        Config::set('venance.payment.gateway_driver', 'paystack');
        Config::set('venance.payment.paystack_base_url', 'https://api.paystack.co');
        Config::set('venance.payment.paystack_secret_key', 'sk_test_venance_secret_123');

        $customer = $this->createCustomer('+2348093334444', 'Yemi', 'Alade', '0x1919191919191919191919191919191919191919', 2);
        $payout = $this->createVerifiedPayout($customer, 'Alade Yemi');
        $admin = StaffUser::query()->create([
            'name' => 'Ops Admin',
            'email' => 'ops-paystack@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::Admin,
            'is_active' => true,
        ]);

        $customerToken = $customer->createToken('customer-api', ['customer'])->plainTextToken;
        $adminToken = $admin->createToken('staff-api', ['staff'])->plainTextToken;

        // Enable Store + Swaps + Earn + Fund floats.
        $this->withToken($adminToken)->patchJson('/api/v1/admin/store/config', [
            'enabled' => true,
            'reason' => 'Enable Store for Paystack integration test',
        ])->assertOk();

        $this->withToken($adminToken)->postJson('/api/v1/admin/store/float/adjust', [
            'operation' => 'deposit',
            'amount_kobo' => 5000000,
            'reason' => 'Fund VAS float',
            'idempotency_key' => 'psk-flt-1',
        ])->assertOk();

        $this->withToken($adminToken)->patchJson('/api/v1/admin/swaps/config', [
            'enabled' => true,
            'reason' => 'Enable Swaps for Paystack transfer test',
        ])->assertOk();

        $ngnSource = LiquiditySource::query()->where('code', 'platform_inventory_ngn')->firstOrFail();
        $this->withToken($adminToken)->postJson("/api/v1/admin/swaps/liquidity/{$ngnSource->id}/adjust", [
            'operation' => 'deposit',
            'amount_base_units' => '5000000',
            'indicative_rate_kobo_per_very' => 15000,
            'reason' => 'Fund swap NGN liquidity',
            'idempotency_key' => 'psk-swp-1',
        ])->assertOk();

        $mtn = StoreProduct::query()->where('code', 'ng_mtn_airtime')->firstOrFail();

        $this->app['auth']->forgetGuards();
        $orderRes = $this->withToken($customerToken)->postJson('/api/v1/store/orders', [
            'product_id' => $mtn->id,
            'denomination_kobo' => 100000, // ₦1,000 -> total 101,500 kobo
            'payment_method' => 'ngn',
            'recipient_identifier' => '08031112222',
            'idempotency_key' => 'psk-order-1',
        ])->assertCreated();
        $orderId = $orderRes->json('order.id');

        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/xyz123',
                    'access_code' => 'xyz123',
                    'reference' => "PSK-STR-{$orderId}-TEST01",
                ],
            ], 200),
            "https://api.paystack.co/transaction/verify/PSK-STR-{$orderId}-TEST01" => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'currency' => 'NGN',
                    'amount' => 101500,
                    'reference' => "PSK-STR-{$orderId}-TEST01",
                ],
            ], 200),
            'https://api.paystack.co/transaction/verify/PSK-UNDERPAID' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'currency' => 'NGN',
                    'amount' => 50000, // Underpaid!
                    'reference' => 'PSK-UNDERPAID',
                ],
            ], 200),
            'https://api.paystack.co/transferrecipient' => Http::response([
                'status' => true,
                'data' => ['recipient_code' => 'RCP_venance_test_1'],
            ], 200),
            'https://api.paystack.co/transfer' => Http::response([
                'status' => true,
                'data' => ['transfer_code' => 'TRF_venance_test_1', 'reference' => 'swp_ref_123', 'status' => 'pending'],
            ], 200),
        ]);

        // 1. Initialize Paystack Store payment.
        $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$orderId}/pay-ngn/initialize")
            ->assertOk()
            ->assertJsonPath('payment.authorization_url', 'https://checkout.paystack.com/xyz123')
            ->assertJsonPath('payment.provider', 'paystack');

        // Verify VTpass-formatted provider prefix and underpaid Paystack reference rejection.
        $this->withToken($customerToken)
            ->postJson("/api/v1/store/orders/{$orderId}/pay-ngn", [
                'idempotency_key' => 'bad-ref-1',
                'payment_reference' => 'PSK-UNDERPAID',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_reference']);

        // Invalid Paystack webhook signature rejected with 401.
        $whData = [
            'event' => 'charge.success',
            'data' => [
                'reference' => "PSK-STR-{$orderId}-TEST01",
                'amount' => 101500,
                'currency' => 'NGN',
                'metadata' => ['domain' => 'store_order', 'store_order_id' => $orderId],
            ],
        ];
        $whJson = json_encode($whData, JSON_THROW_ON_ERROR);
        $validSig = hash_hmac('sha512', $whJson, 'sk_test_venance_secret_123');

        $this->withHeaders(['X-Paystack-Signature' => 'invalid-sig'])
            ->postJson('/api/v1/webhooks/paystack', $whData)
            ->assertStatus(401);

        // Signed Paystack webhook verifies via /transaction/verify and fulfils order idempotently!
        $this->withHeaders(['X-Paystack-Signature' => $validSig])
            ->postJson('/api/v1/webhooks/paystack', $whData)
            ->assertOk()
            ->assertJsonPath('status', 'acknowledged');

        $this->assertSame('fulfilled', StoreOrder::query()->findOrFail($orderId)->status);
        $txRef = ProviderTransaction::query()->where('order_id', $orderId)->value('request_reference');
        $this->assertMatchesRegularExpression('/^\d{12}STR/', $txRef); // Africa/Lagos YYYYMMDDHHII VTpass prefix!

        // 2. Swap VERY -> NGN executes real Paystack transfer recipient + payout flow!
        $quoteId = $this->withToken($customerToken)
            ->postJson('/api/v1/swaps/quotes', [
                'from_asset' => 'VERY',
                'to_asset' => 'NGN',
                'input_amount_base_units' => '10000000000000000000',
            ])
            ->assertCreated()
            ->json('quote.id');

        $this->withToken($customerToken)
            ->postJson("/api/v1/swaps/quotes/{$quoteId}/execute", [
                'idempotency_key' => 'exec-psk-swap-1',
                'payout_account_id' => $payout->id,
            ])
            ->assertOk()
            ->assertJsonPath('execution.settlement_reference', 'TRF_venance_test_1');

        // 3. Unfunded Earn position expires cleanly via MonitorCollateralHealthJob & live custody reconciliation works.
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->patchJson('/api/v1/admin/lending/config', [
            'earn_enabled' => true,
            'reason' => 'Enable earn for expiry cleanup test',
        ])->assertOk();

        $pool = LendingPool::query()->firstOrFail();
        $this->app['auth']->forgetGuards();
        $posId = $this->withToken($customerToken)->postJson('/api/v1/earn/positions', [
            'pool_id' => $pool->id,
            'amount_wei' => '10000000000000000000',
            'accept_terms' => true,
            'terms_version' => $pool->product_terms_version,
        ])->assertCreated()->json('position.id');

        $this->travel(35)->minutes();
        (new MonitorCollateralHealthJob())->handle($this->app->make(CollateralLoanService::class));

        $pos = LendingPosition::query()->findOrFail($posId);
        $this->assertSame('cancelled', $pos->status);
        $this->assertNull($pos->open_expected_deposit_lock);

        $this->app->instance(BlockchainGatewayInterface::class, new class implements BlockchainGatewayInterface {
            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 50000;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::zero(), 50000, 'rpc');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                return null;
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return null;
            }
        });

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/lending/reconcile-onchain')
            ->assertOk()
            ->assertJsonPath('onchain_reconciled', true);
    }

    private function createCustomer(string $phone, string $first, string $last, string $walletAddress, int $kycTier): User
    {
        $user = User::query()->create([
            'phone' => $phone,
            'recovery_email' => strtolower($first).'.'.strtolower($last).'@example.com',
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
}
