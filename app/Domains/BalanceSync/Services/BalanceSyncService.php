<?php

declare(strict_types=1);

namespace App\Domains\BalanceSync\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BalanceSync\Models\WalletBalanceSnapshot;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\Exceptions\BlockchainGatewayException;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use Throwable;

class BalanceSyncService
{
    public function __construct(
        private readonly BlockchainGatewayInterface $gateway,
    ) {
    }

    public function sync(UserWalletAddress $wallet, bool $forceRefresh = false): WalletBalanceSnapshot
    {
        $latest = $wallet->snapshots()->orderByDesc('synced_at')->orderByDesc('id')->first();
        $cacheTtl = max(5, PlatformSettingsCatalog::int('wallet_balance_cache_ttl_seconds', (int) config('venance.wallet.balance_cache_ttl_seconds', 15)));

        if (
            ! $forceRefresh &&
            $latest !== null &&
            ! $latest->is_stale &&
            $latest->synced_at !== null &&
            $latest->synced_at->gt(now()->subSeconds($cacheTtl))
        ) {
            return $latest;
        }

        $now = now();

        try {
            $result = $this->gateway->getNativeBalance($wallet->address);

            $snapshot = WalletBalanceSnapshot::query()->create([
                'wallet_address_id' => $wallet->id,
                'balance_wei' => $result->balance->toWei(),
                'block_number' => $result->blockNumber,
                'rpc_provider' => $this->sanitizeProviderName($result->provider),
                'is_stale' => false,
                'error_message' => null,
                'synced_at' => $now,
            ]);

            $wallet->last_synced_at = $now;
            $wallet->save();

            return $snapshot;
        } catch (BlockchainGatewayException|Throwable $e) {
            // Never overwrite a known cached balance with 0 on transient RPC failure.
            return WalletBalanceSnapshot::query()->create([
                'wallet_address_id' => $wallet->id,
                'balance_wei' => $latest?->balance_wei ?? '0',
                'block_number' => $latest?->block_number,
                'rpc_provider' => $latest?->rpc_provider ?? 'verychain-rpc',
                'is_stale' => true,
                'error_message' => 'VeryChain balance read unavailable; showing last known snapshot.',
                'synced_at' => $now,
            ]);
        }
    }

    private function sanitizeProviderName(string $provider): string
    {
        $host = parse_url($provider, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : substr($provider, 0, 64);
    }
}
