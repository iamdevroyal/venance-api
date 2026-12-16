<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\Escrow\Contracts\EscrowSignerInterface;
use App\Domains\Escrow\Models\EscrowRelease;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class P2PAndEscrowLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_p2p_escrow_lifecycle_kyc_name_matching_and_market_indicators(): void
    {
        $this->seed(DatabaseSeeder::class);

        $seller = $this->createActiveCustomer('+2348050000001', 'Amina', 'Bello', '0x1111111111111111111111111111111111111111');
        $buyer = $this->createActiveCustomer('+2348050000002', 'Tunde', 'Adeyemi', '0x2222222222222222222222222222222222222222');

        $sellerToken = $seller->createToken('customer-api', ['customer'])->plainTextToken;
        $buyerToken = $buyer->createToken('customer-api', ['customer'])->plainTextToken;

        // 1. Third-party bank account name must be rejected by KYC name matching.
        $this->withToken($sellerToken)
            ->postJson('/api/v1/payout-accounts', [
                'bank_code' => '058',
                'bank_name' => 'GTBank',
                'account_number' => '0123456789',
                'account_name' => 'Strangers Third Party Name',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['account_name']);

        // Matching KYC name succeeds.
        $payoutId = $this->withToken($sellerToken)
            ->postJson('/api/v1/payout-accounts', [
                'bank_code' => '058',
                'bank_name' => 'GTBank',
                'account_number' => '0123456789',
                'account_name' => 'Bello Amina',
            ])
            ->assertCreated()
            ->json('payout_account.id');

        // 2. Seller creates VERY sell advertisement (1 VERY = 15,000 kobo = 150 NGN).
        $adId = $this->withToken($sellerToken)
            ->postJson('/api/v1/p2p/ads', [
                'side' => 'sell',
                'price_kobo_per_very' => 15000,
                'total_quantity_wei' => '100000000000000000000', // 100 VERY
                'min_order_wei' => '1000000000000000000',
                'max_order_wei' => '50000000000000000000',
                'payout_account_id' => $payoutId,
            ])
            ->assertCreated()
            ->json('advertisement.id');

        // 3. Buyer initiates order for 10 VERY and locks receiving VeryChain address.
        $this->app['auth']->forgetGuards();
        $buyerDest = '0x3333333333333333333333333333333333333333';
        $orderRes = $this->withToken($buyerToken)
            ->postJson('/api/v1/p2p/orders', [
                'advertisement_id' => $adId,
                'amount_wei' => '10000000000000000000',
                'buyer_destination_address' => $buyerDest,
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'awaiting_very_deposit')
            ->assertJsonPath('order.buyer_destination_address', $buyerDest)
            ->assertJsonPath('order.ngn_payout_instructions', null);

        $orderId = $orderRes->json('order.id');
        $expectedWei = $orderRes->json('order.expected_deposit_wei');
        $escrowAddress = $orderRes->json('order.escrow_address');

        // Mock VeryChain RPC returning confirmed deposit matching seller's linked wallet & unique wei suffix.
        $depositHash = '0x'.str_repeat('ab', 32);
        $this->app->instance(BlockchainGatewayInterface::class, new class($depositHash, $seller->activeWallet->address, $escrowAddress, $expectedWei) implements BlockchainGatewayInterface
        {
            public function __construct(
                private readonly string $hash,
                private readonly string $from,
                private readonly string $to,
                private readonly string $valueWei,
            ) {
            }

            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 6646020;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::fromWei($this->valueWei), 6646020, 'fake-rpc');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                if (strtolower($txHash) !== $this->hash) {
                    return null;
                }

                return new ChainTransactionData(
                    txHash: $this->hash,
                    chainId: 4613,
                    fromAddress: $this->from,
                    toAddress: $this->to,
                    value: WeiAmount::fromWei($this->valueWei),
                    blockNumber: 6646000,
                    blockHash: '0x'.str_repeat('cd', 32),
                    receiptSucceeded: true,
                    confirmations: 21,
                    provider: 'https://rpc.verylabs.io',
                );
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('cd', 32);
            }
        });

        $signerSpy = new class implements EscrowSignerInterface
        {
            public int $calls = 0;

            public string $lastDest = '';

            public string $lastAmount = '';

            public function sendNativeVery(string $destinationAddress, WeiAmount $amount, string $idempotencyKey): array
            {
                $this->calls++;
                $this->lastDest = $destinationAddress;
                $this->lastAmount = $amount->toWei();

                return [
                    'tx_hash' => '0x'.str_repeat('ef', 32),
                    'gas_cost_wei' => '21000000000000',
                ];
            }
        };
        $this->app->instance(EscrowSignerInterface::class, $signerSpy);

        // 4. Seller submits deposit tx hash -> verified on-chain -> NGN instructions unlock.
        $this->app['auth']->forgetGuards();
        $this->withToken($sellerToken)
            ->postJson("/api/v1/p2p/orders/{$orderId}/deposit-hash", ['tx_hash' => $depositHash])
            ->assertOk()
            ->assertJsonPath('deposit.status', 'confirmed')
            ->assertJsonPath('order.status', 'awaiting_settlement_payment');

        // 5. Buyer views unlocked NGN payout instructions and marks payment sent.
        $this->app['auth']->forgetGuards();
        $this->withToken($buyerToken)
            ->getJson("/api/v1/p2p/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('order.ngn_payout_instructions.account_number', '0123456789');

        $this->withToken($buyerToken)
            ->postJson("/api/v1/p2p/orders/{$orderId}/payment-sent", [
                'payment_reference' => 'NIP-987654321',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'payment_under_verification');

        // Buyer cannot release escrow themselves ("I have paid" never releases).
        $this->withToken($buyerToken)
            ->postJson("/api/v1/p2p/orders/{$orderId}/confirm-release")
            ->assertUnprocessable();

        // 6. Seller confirms NGN receipt -> releases VERY to locked buyer destination & updates ledger/market.
        $this->app['auth']->forgetGuards();
        $this->withToken($sellerToken)
            ->postJson("/api/v1/p2p/orders/{$orderId}/confirm-release", [], ['X-Idempotency-Key' => 'rel-1'])
            ->assertOk()
            ->assertJsonPath('order.status', 'completed')
            ->assertJsonPath('release.destination_address', $buyerDest);

        $this->assertSame(1, $signerSpy->calls);
        $this->assertSame($buyerDest, $signerSpy->lastDest);

        // Repeat call with different idempotency key still cannot double-release the same order.
        $this->withToken($sellerToken)
            ->postJson("/api/v1/p2p/orders/{$orderId}/confirm-release", [], ['X-Idempotency-Key' => 'rel-2'])
            ->assertOk();
        $this->assertSame(1, $signerSpy->calls);

        // Open order liability is now 0, platform_fee_revenue is positive.
        $this->assertSame('0', LedgerAccount::query()->where('code', 'escrow_liability_open_orders')->value('balance_base_units'));
        $this->assertGreaterThan(0, (int) LedgerAccount::query()->where('code', 'platform_fee_revenue')->value('balance_base_units'));

        // Public market indicators include the settled trade.
        $this->getJson('/api/v1/market/indicators')
            ->assertOk()
            ->assertJsonPath('trade_count', 1)
            ->assertJsonPath('latest_price_kobo', 15000)
            ->assertJsonPath('confidence_level', 'insufficient');
    }

    public function test_high_value_release_requires_dual_staff_approval(): void
    {
        $this->seed(DatabaseSeeder::class);

        $seller = $this->createActiveCustomer('+2348050000010', 'Emeka', 'Nwosu', '0x4444444444444444444444444444444444444444');
        $buyer = $this->createActiveCustomer('+2348050000011', 'Zainab', 'Musa', '0x5555555555555555555555555555555555555555');
        $sellerToken = $seller->createToken('customer-api', ['customer'])->plainTextToken;
        $buyerToken = $buyer->createToken('customer-api', ['customer'])->plainTextToken;

        $payoutId = $this->withToken($sellerToken)
            ->postJson('/api/v1/payout-accounts', [
                'bank_code' => '044',
                'bank_name' => 'Access Bank',
                'account_number' => '0011223344',
                'account_name' => 'Emeka Nwosu',
            ])->json('payout_account.id');

        $adId = $this->withToken($sellerToken)
            ->postJson('/api/v1/p2p/ads', [
                'side' => 'sell',
                'price_kobo_per_very' => 15000,
                'total_quantity_wei' => '10000000000000000000000', // 10,000 VERY (> 5,000 threshold)
                'min_order_wei' => '1000000000000000000',
                'max_order_wei' => '10000000000000000000000',
                'payout_account_id' => $payoutId,
            ])->json('advertisement.id');

        $this->app['auth']->forgetGuards();
        $orderRes = $this->withToken($buyerToken)->postJson('/api/v1/p2p/orders', [
            'advertisement_id' => $adId,
            'amount_wei' => '6000000000000000000000', // 6,000 VERY
            'buyer_destination_address' => '0x6666666666666666666666666666666666666666',
        ])->assertCreated();

        $orderId = $orderRes->json('order.id');
        $expectedWei = $orderRes->json('order.expected_deposit_wei');
        $escrowAddress = $orderRes->json('order.escrow_address');
        $txHash = '0x'.str_repeat('12', 32);

        $this->app->instance(BlockchainGatewayInterface::class, new class($txHash, $seller->activeWallet->address, $escrowAddress, $expectedWei) implements BlockchainGatewayInterface
        {
            public function __construct(private string $h, private string $f, private string $t, private string $v)
            {
            }

            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 200;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::fromWei($this->v), 200, 'fake');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                return new ChainTransactionData($this->h, 4613, $this->f, $this->t, WeiAmount::fromWei($this->v), 180, '0x'.str_repeat('aa', 32), true, 21, 'fake');
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('aa', 32);
            }
        });

        $signerSpy = new class implements EscrowSignerInterface
        {
            public int $calls = 0;

            public function sendNativeVery(string $destinationAddress, WeiAmount $amount, string $idempotencyKey): array
            {
                $this->calls++;

                return ['tx_hash' => '0x'.str_repeat('99', 32), 'gas_cost_wei' => '0'];
            }
        };
        $this->app->instance(EscrowSignerInterface::class, $signerSpy);

        $this->app['auth']->forgetGuards();
        $this->withToken($sellerToken)->postJson("/api/v1/p2p/orders/{$orderId}/deposit-hash", ['tx_hash' => $txHash])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($buyerToken)->postJson("/api/v1/p2p/orders/{$orderId}/payment-sent", ['payment_reference' => 'NIP-HV-1'])->assertOk();

        $this->app['auth']->forgetGuards();
        $releaseRes = $this->withToken($sellerToken)->postJson("/api/v1/p2p/orders/{$orderId}/confirm-release")
            ->assertOk()
            ->assertJsonPath('release.status', 'approval_required')
            ->assertJsonPath('release.requires_dual_approval', true);

        $this->assertSame(0, $signerSpy->calls);
        $releaseId = $releaseRes->json('release.id');

        $finance = StaffUser::query()->create([
            'name' => 'Finance Approver',
            'email' => 'finance@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::FinanceOperator,
            'is_active' => true,
        ]);
        $financeToken = $finance->createToken('staff-api', ['staff'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($financeToken)
            ->postJson("/api/v1/admin/escrow/releases/{$releaseId}/approve")
            ->assertOk()
            ->assertJsonPath('release.status', 'confirmed');

        $this->assertSame(1, $signerSpy->calls);
        $this->assertSame(OrderStatus::Completed->value, EscrowRelease::query()->find($releaseId)->order->status->value);
    }

    private function createActiveCustomer(string $phone, string $first, string $last, string $walletAddress): User
    {
        $user = User::query()->create([
            'phone' => $phone,
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 2,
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
}
