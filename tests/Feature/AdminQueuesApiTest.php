<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\Escrow\Models\EscrowRelease;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Services\P2PAdvertisementService;
use App\Domains\PaymentVerification\Services\PayoutAccountService;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminQueuesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_queue_and_me_endpoints_enforce_staff_guard_and_rbac(): void
    {
        $this->seed(DatabaseSeeder::class);

        $super = StaffUser::query()->create([
            'name' => 'Super Ops',
            'email' => 'ops-super@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::SuperAdmin,
            'is_active' => true,
        ]);

        $support = StaffUser::query()->create([
            'name' => 'Support Agent',
            'email' => 'ops-support@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::SupportAgent,
            'is_active' => true,
        ]);

        $superToken = $super->createToken('staff-api', ['staff'])->plainTextToken;
        $supportToken = $support->createToken('staff-api', ['staff'])->plainTextToken;

        $this->withToken($superToken)->getJson('/api/v1/admin/auth/me')
            ->assertOk()
            ->assertJsonPath('staff.email', 'ops-super@venance.ng')
            ->assertJsonPath('staff.role', 'super_admin');

        $this->withToken($superToken)->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonStructure([
                'emergency_pause',
                'swaps_enabled',
                'store_enabled',
                'earn_enabled',
                'loans_enabled',
                'counts' => ['users', 'pending_kyc', 'escrow_exceptions', 'pending_releases', 'pending_refunds', 'open_disputes', 'open_risk_alerts'],
            ]);

        foreach (['users', 'kyc/cases', 'risk/alerts', 'escrow/releases', 'escrow/refunds', 'disputes', 'market/trades', 'store/orders'] as $path) {
            $this->withToken($superToken)->getJson("/api/v1/admin/{$path}")->assertOk();
        }

        // Reset cached Sanctum guard between different staff tokens in the same test process
        $this->app['auth']->forgetGuards();

        // Support agent cannot access audit logs, settings updates, or escrow release queue
        $this->withToken($supportToken)->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->withToken($supportToken)->getJson('/api/v1/admin/escrow/releases')->assertForbidden();
        $this->withToken($supportToken)->patchJson('/api/v1/admin/settings', [
            'settings' => [['key' => 'otp_enabled', 'value' => 'true']],
            'reason' => 'Unauthorized check',
        ])->assertForbidden();
        $this->withToken($supportToken)->getJson('/api/v1/admin/users')->assertOk();

        // Super admin can read and update system settings with audit logging
        $this->app['auth']->forgetGuards();
        $this->withToken($superToken)->getJson('/api/v1/admin/settings')
            ->assertOk()
            ->assertJsonStructure(['settings', 'runtime']);

        $this->withToken($superToken)->patchJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'wallet_change_cooldown_hours', 'value' => '6', 'value_type' => 'integer'],
                ['key' => 'otp_enabled', 'value' => 'false', 'value_type' => 'boolean'],
            ],
            'reason' => 'Adjust security cooldown via admin settings test',
        ])->assertOk()
            ->assertJsonPath('updated.wallet_change_cooldown_hours', '6')
            ->assertJsonPath('updated.otp_enabled', 'false');

        $this->getJson('/api/v1/auth/config')
            ->assertOk()
            ->assertJsonPath('wallet_change_cooldown_hours', 6);
    }

    public function test_customer_can_update_profile_details_and_security_pin(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->create([
            'phone' => '+2348082223344',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 0,
        ]);
        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => 'Ade',
            'last_name' => 'Ola',
            'country_code' => 'NG',
        ]);

        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        $this->withToken($token)->patchJson('/api/v1/me', [
            'first_name' => 'Adebayo',
            'middle_name' => 'Kemi',
            'last_name' => 'Olawale',
            'recovery_email' => 'adebayo@venance.ng',
            'date_of_birth' => '1993-04-12',
        ])->assertOk()
            ->assertJsonPath('user.recovery_email', 'adebayo@venance.ng')
            ->assertJsonPath('user.profile.first_name', 'Adebayo')
            ->assertJsonPath('user.profile.date_of_birth', '1993-04-12');

        $this->withToken($token)->postJson('/api/v1/me/pin', [
            'current_pin' => '999999',
            'new_pin' => '246810',
        ])->assertUnprocessable();

        $this->withToken($token)->postJson('/api/v1/me/pin', [
            'current_pin' => '123456',
            'new_pin' => '246810',
        ])->assertOk();

        $this->withToken($token)->postJson('/api/v1/auth/login', [
            'phone' => '+2348082223344',
            'pin' => '246810',
        ])->assertOk();
    }

    public function test_staff_bootstrap_command_creates_admin_with_mfa_and_alert_resolution_works(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('venance:staff-bootstrap', [
            'email' => 'cli-admin@venance.ng',
            '--name' => 'CLI Super Admin',
            '--role' => 'super_admin',
            '--password' => 'CliStrongPass!123',
            '--enable-mfa' => true,
        ])->assertExitCode(0);

        $staff = StaffUser::query()->where('email', 'cli-admin@venance.ng')->firstOrFail();
        $this->assertNotNull($staff->totp_enabled_at);
        $this->assertNotNull($staff->totp_secret);

        $alert = \App\Domains\RiskCompliance\Models\RiskAlert::query()->create([
            'alert_type' => 'manual_review_check',
            'severity' => 'medium',
            'status' => 'open',
            'details' => ['note' => 'audit check'],
        ]);

        $token = $staff->createToken('staff-api', ['staff'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/admin/store/products')
            ->assertOk()
            ->assertJsonStructure(['products']);

        $this->withToken($token)
            ->postJson("/api/v1/admin/risk/alerts/{$alert->id}/resolve", [
                'notes' => 'Reviewed and cleared by risk team',
            ])
            ->assertOk()
            ->assertJsonPath('alert.status', 'resolved');
    }

    public function test_admin_can_update_custody_addresses_and_encrypted_secrets_with_segregation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $super = StaffUser::query()->create([
            'name' => 'Super Config',
            'email' => 'cfg-super@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::SuperAdmin,
            'is_active' => true,
        ]);
        $token = $super->createToken('staff-api', ['staff'])->plainTextToken;

        $newEscrow = '0x111111111111111111111111111111111111aaaa';
        $newEarn = '0x222222222222222222222222222222222222bbbb';
        $newVault = '0x333333333333333333333333333333333333cccc';

        // Reject colliding custody addresses
        $this->withToken($token)->patchJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'escrow_shared_address', 'value' => $newEscrow],
                ['key' => 'earn_pool_address', 'value' => $newEscrow],
            ],
            'reason' => 'Should fail strict segregation',
        ])->assertUnprocessable();

        // Save distinct segregated custody addresses + secret provider credential + RPC URL
        $this->withToken($token)->patchJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'escrow_shared_address', 'value' => $newEscrow],
                ['key' => 'earn_pool_address', 'value' => $newEarn],
                ['key' => 'collateral_vault_address', 'value' => $newVault],
                ['key' => 'paystack_secret_key', 'value' => 'sk_live_secret_123456789'],
                ['key' => 'verychain_rpc_url', 'value' => 'https://rpc.verylabs.io'],
            ],
            'reason' => 'Production custody & Paystack secret configuration',
        ])->assertOk()
            ->assertJsonPath('updated.paystack_secret_key', '[REDACTED]');

        // Secret never leaked via GET /admin/settings or audit logs
        $settingsRes = $this->withToken($token)->getJson('/api/v1/admin/settings')
            ->assertOk()
            ->assertJsonPath('runtime.escrow_shared_address', $newEscrow)
            ->assertJsonPath('runtime.earn_pool_address', $newEarn)
            ->assertJsonPath('runtime.collateral_vault_address', $newVault)
            ->assertJsonPath('runtime.paystack_configured', true);

        $secretEntry = collect($settingsRes->json('settings'))->firstWhere('key', 'paystack_secret_key');
        $this->assertSame('', $secretEntry['value']);
        $this->assertTrue($secretEntry['has_value']);
        $this->assertStringNotContainsString('sk_live_secret', (string) $secretEntry['masked_preview']);
        $this->assertSame('sk_live_secret_123456789', SystemSetting::getSecret('paystack_secret_key'));

        $audit = AdminAuditLog::query()->where('action', 'system.settings_updated')->latest('id')->firstOrFail();
        $this->assertSame('[REDACTED]', $audit->after_state['paystack_secret_key'] ?? null);
    }

    public function test_dual_approval_and_manual_operator_escrow_settlement_pipeline(): void
    {
        $this->seed(DatabaseSeeder::class);

        $network = BlockchainNetwork::query()->where('chain_id', 4613)->firstOrFail();
        $seller = User::query()->create([
            'phone' => '+2348091112233',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 2,
            'phone_verified_at' => now(),
        ]);
        UserProfile::query()->create(['user_id' => $seller->id, 'first_name' => 'Kemi', 'last_name' => 'Ade', 'country_code' => 'NG']);
        UserWalletAddress::query()->create([
            'user_id' => $seller->id,
            'network_id' => $network->id,
            'address' => '0x4444444444444444444444444444444444444444',
            'active_address_lock' => '0x4444444444444444444444444444444444444444',
            'is_primary' => true,
            'is_active' => true,
        ]);

        $buyer = User::query()->create([
            'phone' => '+2348091112244',
            'pin_hash' => Hash::make('654321'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 2,
            'phone_verified_at' => now(),
        ]);

        $payout = app(PayoutAccountService::class)->register($seller->load('profile'), '058', 'GTBank', '0123456789', 'Kemi Ade');
        $ad = app(P2PAdvertisementService::class)->create(
            maker: $seller,
            side: AdSide::Sell,
            priceKoboPerVery: 15000,
            totalQuantityWei: '10000000000000000000000',
            minOrderWei: '100000000000000000000',
            maxOrderWei: '10000000000000000000000',
            payoutAccountId: $payout->id,
        );

        $buyerDest = '0x5555555555555555555555555555555555555555';
        $buyerToken = $buyer->createToken('customer-api', ['customer'])->plainTextToken;
        $orderRes = $this->withToken($buyerToken)->postJson('/api/v1/p2p/orders', [
            'advertisement_id' => $ad->id,
            'amount_wei' => '6000000000000000000000', // high value -> triggers approval_required
            'buyer_destination_address' => $buyerDest,
        ])->assertCreated();

        $orderId = (int) $orderRes->json('order.id');
        $expectedWei = (string) $orderRes->json('order.expected_deposit_wei');
        $escrowAddress = strtolower((string) $orderRes->json('order.escrow_address'));
        $depositTx = '0x'.str_repeat('ab', 32);
        $payoutTx = '0x'.str_repeat('cd', 32);

        $sellerToken = $seller->createToken('customer-api', ['customer'])->plainTextToken;

        $this->app->instance(BlockchainGatewayInterface::class, new class($depositTx, $payoutTx, $seller->activeWallet->address, $escrowAddress, $buyerDest, $expectedWei) implements BlockchainGatewayInterface
        {
            public string $netReleaseWei = '0';

            public function __construct(
                private string $depHash,
                private string $payHash,
                private string $sellerAddr,
                private string $escrowAddr,
                private string $buyerAddr,
                private string $depWei,
            ) {
            }

            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 500;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::fromWei($this->depWei), 500, 'fake');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                $norm = strtolower($txHash);
                if ($norm === $this->depHash) {
                    return new ChainTransactionData($this->depHash, 4613, $this->sellerAddr, $this->escrowAddr, WeiAmount::fromWei($this->depWei), 480, '0x'.str_repeat('11', 32), true, 21, 'fake');
                }
                if ($norm === $this->payHash) {
                    return new ChainTransactionData($this->payHash, 4613, $this->escrowAddr, $this->buyerAddr, WeiAmount::fromWei($this->netReleaseWei), 495, '0x'.str_repeat('22', 32), true, 6, 'fake');
                }

                return null;
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return $blockNumber === 480 ? '0x'.str_repeat('11', 32) : '0x'.str_repeat('22', 32);
            }
        });

        $this->app['auth']->forgetGuards();
        $this->withToken($sellerToken)->postJson("/api/v1/p2p/orders/{$orderId}/deposit-hash", ['tx_hash' => $depositTx])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($buyerToken)->postJson("/api/v1/p2p/orders/{$orderId}/payment-sent", ['payment_reference' => 'NIP-MANUAL-01'])->assertOk();

        $this->app['auth']->forgetGuards();
        $releaseRes = $this->withToken($sellerToken)->postJson("/api/v1/p2p/orders/{$orderId}/confirm-release")
            ->assertOk()
            ->assertJsonPath('release.status', 'approval_required');

        $releaseId = (int) $releaseRes->json('release.id');
        app(BlockchainGatewayInterface::class)->netReleaseWei = (string) $releaseRes->json('release.net_amount_wei');

        $finance = StaffUser::query()->create([
            'name' => 'Finance Manual',
            'email' => 'fin-manual@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::FinanceOperator,
            'is_active' => true,
        ]);
        $finToken = $finance->createToken('staff-api', ['staff'])->plainTextToken;

        // Overview counts include approval_required items accurately
        $this->app['auth']->forgetGuards();
        $this->withToken($finToken)->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonPath('counts.pending_releases', 1);

        // Cannot manual-settle before dual approval
        $this->withToken($finToken)->postJson("/api/v1/admin/escrow/releases/{$releaseId}/manual-settle", [
            'tx_hash' => $payoutTx,
            'notes' => 'Premature settle attempt',
        ])->assertUnprocessable();

        // Approve moves release into awaiting_manual_payout when DisabledDevEscrowSigner / manual mode active
        $this->withToken($finToken)->postJson("/api/v1/admin/escrow/releases/{$releaseId}/approve")
            ->assertOk()
            ->assertJsonPath('release.status', 'awaiting_manual_payout');

        // Operator records verified on-chain payout tx_hash
        $this->withToken($finToken)->postJson("/api/v1/admin/escrow/releases/{$releaseId}/manual-settle", [
            'tx_hash' => $payoutTx,
            'notes' => 'Hardware-wallet payout signed and broadcast',
        ])->assertOk()
            ->assertJsonPath('release.status', 'confirmed')
            ->assertJsonPath('release.tx_hash', $payoutTx);

        $this->assertSame('completed', EscrowRelease::query()->findOrFail($releaseId)->order->status->value);
    }
}
