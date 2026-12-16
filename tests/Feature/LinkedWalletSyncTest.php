<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\BlockchainGateway\Exceptions\BlockchainGatewayException;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\Ledger\Models\LedgerEntry;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LinkedWalletSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallet_registration_reads_balance_without_touching_ledger_and_handles_rpc_outage(): void
    {
        $this->seed(DatabaseSeeder::class);

        $gateway = new class implements BlockchainGatewayInterface
        {
            public bool $shouldFail = false;

            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 6645453;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                if ($this->shouldFail) {
                    throw new BlockchainGatewayException('Simulated RPC timeout');
                }

                return new BalanceReadResult(
                    balance: WeiAmount::fromVeryString('42.5'),
                    blockNumber: 6645453,
                    provider: 'https://rpc.verylabs.io',
                );
            }

            public function getTransactionDetails(string $txHash): ?ChainTransactionData
            {
                return null;
            }

            public function getBlockHash(int $blockNumber): ?string
            {
                return null;
            }
        };

        $this->app->instance(BlockchainGatewayInterface::class, $gateway);

        $user = User::query()->create([
            'phone' => '+2348031112222',
            'pin_hash' => Hash::make('654321'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 1,
            'phone_verified_at' => now(),
        ]);

        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        $create = $this->withToken($token)
            ->postJson('/api/v1/wallets', [
                'address' => '0xAaBbCcDdEeFf0011223344556677889900aAbBcC',
                'label' => 'My VeryWallet',
            ])
            ->assertCreated()
            ->assertJsonPath('wallet.is_read_only', true)
            ->assertJsonPath('wallet.balance_wei', '42500000000000000000')
            ->assertJsonPath('wallet.balance_very', '42.5')
            ->assertJsonPath('wallet.is_stale', false);

        // Linked read-only wallet sync must never create platform ledger entries.
        $this->assertSame(0, LedgerEntry::query()->count());

        $walletId = $create->json('wallet.id');

        // Simulate RPC outage: last known balance (42.5 VERY) must remain visible with is_stale = true.
        $gateway->shouldFail = true;

        $this->withToken($token)
            ->postJson("/api/v1/wallets/{$walletId}/refresh")
            ->assertOk()
            ->assertJsonPath('wallet.balance_wei', '42500000000000000000')
            ->assertJsonPath('wallet.balance_very', '42.5')
            ->assertJsonPath('wallet.is_stale', true);

        // Cooling-off period prevents immediate address replacement.
        $this->withToken($token)
            ->postJson('/api/v1/wallets', [
                'address' => '0x9999999999999999999999999999999999999999',
            ])
            ->assertUnprocessable();
    }

    public function test_same_public_address_cannot_be_actively_linked_to_two_accounts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->app->instance(BlockchainGatewayInterface::class, new class implements BlockchainGatewayInterface
        {
            public function assertChainId(): int
            {
                return 4613;
            }

            public function getHeadBlockNumber(): int
            {
                return 100;
            }

            public function getNativeBalance(string $address): BalanceReadResult
            {
                return new BalanceReadResult(WeiAmount::zero(), 100, 'fake');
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

        $userA = User::query()->create([
            'phone' => '+2348031113333',
            'pin_hash' => Hash::make('111111'),
            'status' => AccountStatus::Active,
            'phone_verified_at' => now(),
        ]);

        $userB = User::query()->create([
            'phone' => '+2348031114444',
            'pin_hash' => Hash::make('222222'),
            'status' => AccountStatus::Active,
            'phone_verified_at' => now(),
        ]);

        $tokenA = $userA->createToken('customer-api', ['customer'])->plainTextToken;
        $tokenB = $userB->createToken('customer-api', ['customer'])->plainTextToken;

        $sharedAddr = '0x1234567890abcdef1234567890abcdef12345678';

        $this->withToken($tokenA)
            ->postJson('/api/v1/wallets', ['address' => $sharedAddr])
            ->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->withToken($tokenB)
            ->postJson('/api/v1/wallets', ['address' => '0x'.strtoupper(substr($sharedAddr, 2))])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address']);
    }
}
