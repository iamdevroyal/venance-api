<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\Contracts\ExplorerClientInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\Escrow\Contracts\EscrowSignerInterface;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Services\EscrowDepositService;
use App\Domains\Escrow\Services\EscrowDiscoveryService;
use App\Domains\Escrow\Services\EscrowReconciliationService;
use App\Domains\Escrow\Services\EscrowRefundService;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\P2PMarketplace\Jobs\ExpireStaleOrdersJob;
use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Services\P2PAdvertisementService;
use App\Domains\P2PMarketplace\Services\P2POrderService;
use App\Domains\PaymentVerification\Services\PayoutAccountService;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EscrowAdversarialTest extends TestCase
{
    use RefreshDatabase;

    public function test_prevents_tx_hash_hijacking_duplicate_allocation_and_reorg_funding(): void
    {
        $this->seed(DatabaseSeeder::class);

        [$sellerA, $orderA] = $this->setupOrder('+2348060000001', 'Victim', 'Seller', '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', '+2348060000002');
        [$attacker, $attackerOrder] = $this->setupOrder('+2348060000003', 'Attacker', 'User', '0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', '+2348060000004');

        $victimTxHash = '0x'.str_repeat('77', 32);

        $gateway = new class($victimTxHash, $sellerA->activeWallet->address, $orderA->escrow_address, $orderA->expected_deposit_wei) implements BlockchainGatewayInterface
        {
            public int $confirmations = 5; // Initially below 12

            public string $canonicalBlockHash;

            public string $receiptBlockHash;

            public function __construct(
                private string $h,
                private string $f,
                private string $t,
                private string $v,
            ) {
                $this->receiptBlockHash = '0x'.str_repeat('aa', 32);
                $this->canonicalBlockHash = $this->receiptBlockHash;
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
                return new BalanceReadResult(WeiAmount::zero(), 1000, 'fake');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                if (strtolower($txHash) !== $this->h) {
                    return null;
                }

                return new ChainTransactionData($this->h, 4613, $this->f, $this->t, WeiAmount::fromWei($this->v), 990, $this->receiptBlockHash, true, $this->confirmations, 'fake');
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return $this->canonicalBlockHash;
            }
        };

        $this->app->instance(BlockchainGatewayInterface::class, $gateway);
        $depositService = app(EscrowDepositService::class);

        // 1. Attacker tries to hijack victim's tx_hash for attacker's order -> routed to exception, order untouched!
        $hijackAttempt = $depositService->submitHintAndVerify($attackerOrder, $attacker, $victimTxHash);
        $this->assertSame('exception', $hijackAttempt->status);
        $this->assertSame('unexpected_sender_or_hijack_attempt', $hijackAttempt->exception_reason);
        $this->assertNull($hijackAttempt->order_id);
        $this->assertSame(OrderStatus::AwaitingVeryDeposit, $attackerOrder->fresh()->status);
        $this->assertDatabaseHas('risk_alerts', ['alert_type' => 'unexpected_sender_or_hijack_attempt']);

        // 2. Victim submits with only 5 confirmations (< 12 required) -> stays awaiting_chain_confirmation.
        $unconfirmed = $depositService->submitHintAndVerify($orderA, $sellerA, $victimTxHash);
        $this->assertSame('confirming', $unconfirmed->status);
        $this->assertSame(OrderStatus::AwaitingChainConfirmation, $orderA->fresh()->status);

        // 3. Confirmations reach 15, BUT a chain reorg altered the canonical block hash -> blocked & alerted.
        $gateway->confirmations = 15;
        $gateway->canonicalBlockHash = '0x'.str_repeat('ff', 32);
        $reorged = $depositService->submitHintAndVerify($orderA, $sellerA, $victimTxHash);
        $this->assertSame('exception', $reorged->status);
        $this->assertSame('chain_reorg_detected', $reorged->exception_reason);
        $this->assertSame(OrderStatus::AwaitingChainConfirmation, $orderA->fresh()->status);

        // 4. Canonical block restored -> order funds; duplicate allocation to another order throws ValidationException.
        $gateway->canonicalBlockHash = $gateway->receiptBlockHash;
        $confirmed = $depositService->submitHintAndVerify($orderA, $sellerA, $victimTxHash);
        $this->assertSame('confirmed', $confirmed->status);
        $this->assertSame(OrderStatus::AwaitingSettlementPayment, $orderA->fresh()->status);

        $this->expectException(ValidationException::class);
        $depositService->submitHintAndVerify($attackerOrder, $attacker, $victimTxHash);
    }

    public function test_routes_short_late_and_failed_deposits_to_exception_queue(): void
    {
        $this->seed(DatabaseSeeder::class);

        [$seller, $order] = $this->setupOrder('+2348060000010', 'Bola', 'Sadiq', '0xcccccccccccccccccccccccccccccccccccccccc', '+2348060000011');
        $shortTx = '0x'.str_repeat('31', 32);
        $failedTx = '0x'.str_repeat('32', 32);

        $this->app->instance(BlockchainGatewayInterface::class, new class($shortTx, $failedTx, $seller->activeWallet->address, $order->escrow_address) implements BlockchainGatewayInterface
        {
            public function __construct(private string $shortTx, private string $failedTx, private string $from, private string $to)
            {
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
                return new BalanceReadResult(WeiAmount::zero(), 500, 'fake');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                if ($txHash === $this->shortTx) {
                    return new ChainTransactionData($this->shortTx, 4613, $this->from, $this->to, WeiAmount::fromWei('1000'), 480, '0x'.str_repeat('11', 32), true, 21, 'fake');
                }
                if ($txHash === $this->failedTx) {
                    return new ChainTransactionData($this->failedTx, 4613, $this->from, $this->to, WeiAmount::fromWei('1000000000000000000'), 480, '0x'.str_repeat('11', 32), false, 21, 'fake');
                }

                return null;
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('11', 32);
            }
        });

        $depositService = app(EscrowDepositService::class);

        $shortDep = $depositService->submitHintAndVerify($order, $seller, $shortTx);
        $this->assertSame('short_deposit', $shortDep->exception_reason);
        $this->assertSame(OrderStatus::AwaitingVeryDeposit, $order->fresh()->status);

        $failedDep = $depositService->submitHintAndVerify($order, $seller, $failedTx);
        $this->assertSame('failed_onchain_receipt', $failedDep->exception_reason);
        $this->assertSame(OrderStatus::AwaitingVeryDeposit, $order->fresh()->status);
    }

    public function test_veryscan_discovery_and_reconciliation_mismatch_alert(): void
    {
        $this->seed(DatabaseSeeder::class);

        [$seller, $order] = $this->setupOrder('+2348060000020', 'Kemi', 'Balogun', '0xdddddddddddddddddddddddddddddddddddddddd', '+2348060000021');
        $discoveredHash = '0x'.str_repeat('55', 32);

        $this->app->instance(ExplorerClientInterface::class, new class($discoveredHash, $order->escrow_address) implements ExplorerClientInterface
        {
            public function __construct(private string $h, private string $escrow)
            {
            }

            public function getAddressDetails(string $address): ?array
            {
                return null;
            }

            public function getAddressTransactions(string $address, ?array $cursor = null): array
            {
                return [
                    'items' => [
                        ['hash' => $this->h, 'to' => ['hash' => $this->escrow]],
                    ],
                    'next_page_params' => null,
                ];
            }

            public function getMultiBalances(array $addresses): array
            {
                return [];
            }

            public function getTransactionInfo(string $txHash): ?array
            {
                return null;
            }

            public function getPendingTransactions(string $address): array
            {
                return [];
            }
        });

        $gateway = new class($discoveredHash, $seller->activeWallet->address, $order->escrow_address, $order->expected_deposit_wei) implements BlockchainGatewayInterface
        {
            public string $onchainBalance;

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
                return 800;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::fromWei($this->onchainBalance), 800, 'fake');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                return new ChainTransactionData($this->h, 4613, $this->f, $this->t, WeiAmount::fromWei($this->v), 780, '0x'.str_repeat('22', 32), true, 21, 'fake');
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('22', 32);
            }
        };
        $this->app->instance(BlockchainGatewayInterface::class, $gateway);

        // Chain monitor discovers deposit via VeryScan and verifies via JSON-RPC.
        $found = app(EscrowDiscoveryService::class)->scanSharedEscrowAddress();
        $this->assertCount(1, $found);
        $this->assertSame('confirmed', $found[0]->status);
        $this->assertSame(OrderStatus::AwaitingSettlementPayment, $order->fresh()->status);

        // Reconciliation passes when on-chain matches ledger liability.
        $okRecon = app(EscrowReconciliationService::class)->reconcile();
        $this->assertTrue($okRecon['is_balanced']);

        // Simulate missing on-chain funds -> reconciliation fails and raises critical RiskAlert.
        $gateway->onchainBalance = '0';
        $badRecon = app(EscrowReconciliationService::class)->reconcile();
        $this->assertFalse($badRecon['is_balanced']);
        $this->assertDatabaseHas('risk_alerts', [
            'alert_type' => 'escrow_reconciliation_mismatch',
            'severity' => 'critical',
        ]);
        $this->assertGreaterThan(0, RiskAlert::query()->count());
        $this->assertInstanceOf(EscrowDeposit::class, $found[0]);
        app(LedgerService::class);
        new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Debit, AssetCode::VERY, '1');
    }

    public function test_refund_returns_funds_to_verified_sender_and_expiry_job_restores_liquidity(): void
    {
        $this->seed(DatabaseSeeder::class);

        [$seller, $order] = $this->setupOrder('+2348060000030', 'Ngozi', 'Eze', '0x1111111111111111111111111111111111112222', '+2348060000031');

        // Unfunded order past deposit_deadline expires and restores ad liquidity.
        $order->deposit_deadline_at = now()->subMinute();
        $order->save();

        app(ExpireStaleOrdersJob::class)->handle(app(P2POrderService::class));

        $this->assertSame(OrderStatus::Expired, $order->fresh()->status);
        $this->assertSame('100000000000000000000', $order->advertisement->fresh()->available_quantity_wei);

        // Late deposit arriving on expired order routes to exception and refunds to verified tx.from.
        $lateTx = '0x'.str_repeat('88', 32);
        $this->app->instance(BlockchainGatewayInterface::class, new class($lateTx, $seller->activeWallet->address, $order->escrow_address, $order->expected_deposit_wei) implements BlockchainGatewayInterface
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
                return 900;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::fromWei($this->v), 900, 'fake');
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                return new ChainTransactionData($this->h, 4613, $this->f, $this->t, WeiAmount::fromWei($this->v), 880, '0x'.str_repeat('44', 32), true, 21, 'fake');
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return '0x'.str_repeat('44', 32);
            }
        });

        $signerSpy = new class implements EscrowSignerInterface
        {
            public string $refundTo = '';

            public function sendNativeVery(string $destinationAddress, WeiAmount $amount, string $idempotencyKey): array
            {
                $this->refundTo = $destinationAddress;

                return ['tx_hash' => '0x'.str_repeat('aa', 32), 'gas_cost_wei' => '0'];
            }
        };
        $this->app->instance(EscrowSignerInterface::class, $signerSpy);

        $deposit = app(EscrowDepositService::class)->submitHintAndVerify($order->fresh(), $seller, $lateTx);
        $this->assertSame('exception', $deposit->status);
        $this->assertSame('late_deposit_after_deadline', $deposit->exception_reason);

        $disputeOfficer = StaffUser::query()->create([
            'name' => 'Dispute Officer',
            'email' => 'dispute@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::DisputeOfficer,
            'is_active' => true,
        ]);

        $refund = app(EscrowRefundService::class)->initiateAndExecuteRefund(
            deposit: $deposit,
            staff: $disputeOfficer,
            reason: 'Late deposit after expiry',
            idempotencyKey: 'refund-late-1',
            deductRefundGas: true,
        );

        $this->assertSame('confirmed', $refund->status);
        $this->assertSame($seller->activeWallet->address, $signerSpy->refundTo);
        $this->assertSame(OrderStatus::Refunded, $order->fresh()->status);
    }

    /**
     * @return array{0: User, 1: P2POrder}
     */
    private function setupOrder(string $sellerPhone, string $first, string $last, string $sellerWallet, string $buyerPhone): array
    {
        $seller = User::query()->create([
            'phone' => $sellerPhone,
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 2,
            'phone_verified_at' => now(),
        ]);
        UserProfile::query()->create(['user_id' => $seller->id, 'first_name' => $first, 'last_name' => $last, 'country_code' => 'NG']);
        $network = BlockchainNetwork::query()->where('chain_id', 4613)->firstOrFail();
        UserWalletAddress::query()->create([
            'user_id' => $seller->id,
            'network_id' => $network->id,
            'address' => strtolower($sellerWallet),
            'active_address_lock' => strtolower($sellerWallet),
            'is_primary' => true,
            'is_active' => true,
        ]);

        $buyer = User::query()->create([
            'phone' => $buyerPhone,
            'pin_hash' => Hash::make('654321'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 2,
            'phone_verified_at' => now(),
        ]);

        $payout = app(PayoutAccountService::class)->register($seller->load('profile'), '058', 'GTBank', '0123456789', "{$first} {$last}");
        $ad = app(P2PAdvertisementService::class)->create(
            maker: $seller,
            side: AdSide::Sell,
            priceKoboPerVery: 15000,
            totalQuantityWei: '100000000000000000000',
            minOrderWei: '1000000000000000000',
            maxOrderWei: '50000000000000000000',
            payoutAccountId: $payout->id,
        );

        $order = app(P2POrderService::class)->createOrder(
            taker: $buyer,
            ad: $ad,
            baseVeryAmountWei: '10000000000000000000',
            buyerDestinationAddress: '0xeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
        );

        return [$seller->load('activeWallet'), $order];
    }
}
