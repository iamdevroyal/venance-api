<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\Escrow\Jobs\VerifyConfirmingDepositsJob;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Models\EscrowWalletConfiguration;
use App\Domains\Escrow\Services\EscrowDepositService;
use App\Domains\Escrow\Services\EscrowReconciliationService;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\IdentityAccess\Services\OtpService;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\MarketData\Models\MarketPriceSnapshot;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Services\P2PAdvertisementService;
use App\Domains\P2PMarketplace\Services\P2POrderService;
use App\Domains\PaymentVerification\Services\PayoutAccountService;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductionHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_pin_recovery_locks_wallet_changes_and_kyc_upgrade_works(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->create([
            'phone' => '+2348070000001',
            'recovery_email' => 'user@example.com',
            'pin_hash' => Hash::make('111111'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 0,
            'phone_verified_at' => now(),
        ]);
        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => 'Ibrahim',
            'last_name' => 'Sule',
            'country_code' => 'NG',
        ]);

        $otp = app(OtpService::class)->issue('+2348070000001', 'recovery');

        $this->postJson('/api/v1/auth/recover-pin', [
            'phone' => '08070000001',
            'otp_code' => $otp,
            'new_pin' => '999999',
            'recovery_email' => 'user@example.com',
        ])->assertOk();

        // Login with new PIN works, old PIN fails.
        $this->postJson('/api/v1/auth/login', ['phone' => '08070000001', 'pin' => '111111'])->assertUnprocessable();
        $token = $this->postJson('/api/v1/auth/login', ['phone' => '08070000001', 'pin' => '999999'])->assertOk()->json('token');

        // Linked wallet change is blocked during recovery cooldown.
        $this->withToken($token)
            ->postJson('/api/v1/wallets', ['address' => '0x1234567890abcdef1234567890abcdef12345678'])
            ->assertUnprocessable();

        // Submit KYC Tier 1 (NIN) and approve via compliance officer.
        $kycId = $this->withToken($token)
            ->postJson('/api/v1/kyc', [
                'target_tier' => 1,
                'id_type' => 'nin',
                'id_number' => '12345678901',
            ])
            ->assertCreated()
            ->json('kyc_case.id');

        $compliance = StaffUser::query()->create([
            'name' => 'Compliance Officer',
            'email' => 'compliance@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::ComplianceOfficer,
            'is_active' => true,
        ]);
        $staffToken = $compliance->createToken('staff-api', ['staff'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($staffToken)
            ->postJson("/api/v1/admin/kyc/{$kycId}/review", [
                'decision' => 'approved',
                'notes' => 'NIN verified',
            ])
            ->assertOk()
            ->assertJsonPath('kyc_case.status', 'approved');

        $this->assertSame(1, $user->fresh()->kyc_tier);
    }

    public function test_paystack_bank_resolver_prevents_spoofed_client_account_name(): void
    {
        $this->seed(DatabaseSeeder::class);
        config()->set('venance.payment.bank_resolver_driver', 'paystack');
        config()->set('venance.payment.paystack_secret_key', 'sk_test_dummy');

        Http::fake([
            'https://api.paystack.co/bank/resolve*' => Http::response([
                'status' => true,
                'data' => [
                    'account_number' => '0123456789',
                    'account_name' => 'OTHER PERSON NAME',
                ],
            ], 200),
        ]);

        $user = User::query()->create([
            'phone' => '+2348070000002',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'phone_verified_at' => now(),
        ]);
        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => 'Ada',
            'last_name' => 'Okonkwo',
            'country_code' => 'NG',
        ]);
        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        // Even if client passes "Ada Okonkwo", Paystack returns "OTHER PERSON NAME" -> rejected!
        $this->withToken($token)
            ->postJson('/api/v1/payout-accounts', [
                'bank_code' => '058',
                'bank_name' => 'GTBank',
                'account_number' => '0123456789',
                'account_name' => 'Ada Okonkwo',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['account_name']);
    }

    public function test_confirming_deposits_job_advances_finality_and_reconciliation_alerts_on_surplus(): void
    {
        $this->seed(DatabaseSeeder::class);

        $seller = User::query()->create([
            'phone' => '+2348070000003',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'phone_verified_at' => now(),
        ]);
        UserProfile::query()->create(['user_id' => $seller->id, 'first_name' => 'Yusuf', 'last_name' => 'Danladi', 'country_code' => 'NG']);
        $network = BlockchainNetwork::query()->where('chain_id', 4613)->firstOrFail();
        $wallet = UserWalletAddress::query()->create([
            'user_id' => $seller->id,
            'network_id' => $network->id,
            'address' => '0x7777777777777777777777777777777777777777',
            'active_address_lock' => '0x7777777777777777777777777777777777777777',
            'is_primary' => true,
            'is_active' => true,
        ]);

        $buyer = User::query()->create([
            'phone' => '+2348070000004',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'phone_verified_at' => now(),
        ]);

        $payout = app(PayoutAccountService::class)->register($seller->load('profile'), '058', 'GTBank', '0123456789', 'Yusuf Danladi');
        $ad = app(P2PAdvertisementService::class)->create($seller, AdSide::Sell, 15000, '100000000000000000000', '1000000000000000000', '50000000000000000000', $payout->id);
        $order = app(P2POrderService::class)->createOrder($buyer, $ad, '5000000000000000000', '0x8888888888888888888888888888888888888888');

        $this->assertSame(
            $order->expected_deposit_wei,
            EscrowWalletConfiguration::query()->where('is_active', true)->value('current_open_liability_wei'),
        );

        $txHash = '0x'.str_repeat('66', 32);
        $gateway = new class($txHash, $wallet->address, $order->escrow_address, $order->expected_deposit_wei) implements BlockchainGatewayInterface
        {
            public int $confirmations = 3;

            public string $onchainBalance = '0';

            public function __construct(private string $h, private string $f, private string $t, private string $v)
            {
                $this->onchainBalance = $v;
            }

            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 1000;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::fromWei($this->onchainBalance), 1000, 'fake');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                return new ChainTransactionData($this->h, 4613, $this->f, $this->t, WeiAmount::fromWei($this->v), 990, '0x'.str_repeat('ab', 32), true, $this->confirmations, 'fake');
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('ab', 32);
            }
        };
        $this->app->instance(BlockchainGatewayInterface::class, $gateway);

        // Initial submission at 3 confirmations -> confirming.
        $deposit = app(EscrowDepositService::class)->submitHintAndVerify($order, $seller, $txHash);
        $this->assertSame('confirming', $deposit->status);

        // Confirmations advance to 14 -> VerifyConfirmingDepositsJob promotes to confirmed + unlocks payment.
        $gateway->confirmations = 14;
        app(VerifyConfirmingDepositsJob::class)->handle(app(EscrowDepositService::class));

        $this->assertSame('confirmed', EscrowDeposit::query()->find($deposit->id)->status);
        $this->assertSame(OrderStatus::AwaitingSettlementPayment, $order->fresh()->status);

        // Strict zero-variance reconciliation alerts even on unexpected surplus.
        $gateway->onchainBalance = bcadd($order->expected_deposit_wei, '99999', 0);
        $recon = app(EscrowReconciliationService::class)->reconcile();
        $this->assertFalse($recon['is_balanced']);

        // Market indicators GET uses cache without inserting duplicate snapshot rows on every request.
        $this->getJson('/api/v1/market/indicators')->assertOk();
        $countAfterFirst = MarketPriceSnapshot::query()->count();
        $this->getJson('/api/v1/market/indicators')->assertOk();
        $this->assertSame($countAfterFirst, MarketPriceSnapshot::query()->count());
    }
}
