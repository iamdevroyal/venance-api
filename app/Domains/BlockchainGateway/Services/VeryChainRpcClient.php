<?php

declare(strict_types=1);

namespace App\Domains\BlockchainGateway\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;
use App\Domains\BlockchainGateway\Exceptions\BlockchainGatewayException;
use App\Domains\BlockchainGateway\Exceptions\ChainMismatchException;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class VeryChainRpcClient implements BlockchainGatewayInterface
{
    public function assertChainId(): int
    {
        $expected = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613));
        [$rawChainId] = $this->callWithFallback('eth_chainId', []);

        if (! is_string($rawChainId)) {
            throw new BlockchainGatewayException('Invalid eth_chainId response from VeryChain RPC.');
        }

        $actual = (int) hexdec($rawChainId);
        if ($actual !== $expected) {
            throw new ChainMismatchException("Chain ID mismatch: expected {$expected}, got {$actual}.");
        }

        return $actual;
    }

    public function getHeadBlockNumber(): int
    {
        $this->assertChainId();
        [$rawBlock] = $this->callWithFallback('eth_blockNumber', []);

        if (! is_string($rawBlock)) {
            throw new BlockchainGatewayException('Invalid eth_blockNumber response from VeryChain RPC.');
        }

        return (int) hexdec($rawBlock);
    }

    public function getNativeBalance(string $address): BalanceReadResult
    {
        $this->assertChainId();
        [$rawBalance, $provider] = $this->callWithFallback('eth_getBalance', [strtolower($address), 'latest']);
        [$rawBlock] = $this->callWithFallback('eth_blockNumber', []);

        if (! is_string($rawBalance)) {
            throw new BlockchainGatewayException('Invalid eth_getBalance response from VeryChain RPC.');
        }

        return new BalanceReadResult(
            balance: WeiAmount::fromHex($rawBalance),
            blockNumber: is_string($rawBlock) ? (int) hexdec($rawBlock) : null,
            provider: $provider,
        );
    }

    public function getTransactionDetails(string $txHash): ?ChainTransactionData
    {
        $chainId = $this->assertChainId();
        $normalizedHash = strtolower($txHash);

        [$tx, $provider] = $this->callWithFallback('eth_getTransactionByHash', [$normalizedHash]);
        if (! is_array($tx)) {
            return null;
        }

        [$receipt] = $this->callWithFallback('eth_getTransactionReceipt', [$normalizedHash]);
        $blockNumber = isset($tx['blockNumber']) && is_string($tx['blockNumber'])
            ? (int) hexdec($tx['blockNumber'])
            : null;

        $confirmations = 0;
        if ($blockNumber !== null) {
            $headBlock = $this->getHeadBlockNumber();
            if ($headBlock >= $blockNumber) {
                $confirmations = ($headBlock - $blockNumber) + 1;
            }
        }

        $receiptSucceeded = null;
        if (is_array($receipt) && isset($receipt['status']) && is_string($receipt['status'])) {
            $receiptSucceeded = strtolower($receipt['status']) === '0x1';
        }

        $valueHex = is_string($tx['value'] ?? null) ? $tx['value'] : '0x0';

        return new ChainTransactionData(
            txHash: strtolower((string) ($tx['hash'] ?? $normalizedHash)),
            chainId: $chainId,
            fromAddress: strtolower((string) ($tx['from'] ?? '')),
            toAddress: isset($tx['to']) && is_string($tx['to']) ? strtolower($tx['to']) : null,
            value: WeiAmount::fromHex($valueHex),
            blockNumber: $blockNumber,
            blockHash: isset($tx['blockHash']) && is_string($tx['blockHash']) ? strtolower($tx['blockHash']) : null,
            receiptSucceeded: $receiptSucceeded,
            confirmations: $confirmations,
            provider: $provider,
        );
    }

    public function getBlockHash(int $blockNumber): ?string
    {
        $this->assertChainId();
        $hexBlock = '0x'.dechex($blockNumber);
        [$block] = $this->callWithFallback('eth_getBlockByNumber', [$hexBlock, false]);

        if (! is_array($block) || ! isset($block['hash']) || ! is_string($block['hash'])) {
            return null;
        }

        return strtolower($block['hash']);
    }

    /**
     * @param  array<int, mixed>  $params
     * @return array{0: mixed, 1: string}
     */
    private function callWithFallback(string $method, array $params): array
    {
        $primary = PlatformSettingsCatalog::string('verychain_rpc_url', (string) config('verychain.rpc_url', 'https://rpc.verylabs.io'));
        $fallback = PlatformSettingsCatalog::string('verychain_fallback_rpc_url', (string) (config('verychain.fallback_rpc_url') ?? ''));
        $endpoints = array_values(array_filter([$primary, $fallback], static fn (string $u): bool => trim($u) !== ''));

        $lastException = null;
        foreach ($endpoints as $endpoint) {
            try {
                $result = $this->postJsonRpc((string) $endpoint, $method, $params);
                return [$result, (string) $endpoint];
            } catch (ChainMismatchException $e) {
                throw $e;
            } catch (BlockchainGatewayException $e) {
                $lastException = $e;
            }
        }

        throw $lastException ?? new BlockchainGatewayException("No VeryChain RPC endpoints configured for {$method}.");
    }

    /**
     * @param  array<int, mixed>  $params
     */
    private function postJsonRpc(string $endpoint, string $method, array $params): mixed
    {
        $timeout = max(2, PlatformSettingsCatalog::int('verychain_rpc_timeout_seconds', (int) config('verychain.rpc_timeout_seconds', 8)));

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post($endpoint, [
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'method' => $method,
                    'params' => $params,
                ]);
        } catch (ConnectionException $e) {
            throw new BlockchainGatewayException("VeryChain RPC connection failure on {$method}: {$e->getMessage()}", 0, $e);
        }

        if (! $response->successful()) {
            throw new BlockchainGatewayException("VeryChain RPC HTTP {$response->status()} on {$method}.");
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new BlockchainGatewayException("Malformed JSON-RPC payload on {$method}.");
        }

        if (isset($payload['error'])) {
            $message = is_array($payload['error']) ? (string) ($payload['error']['message'] ?? 'Unknown RPC error') : 'RPC error';
            throw new BlockchainGatewayException("VeryChain RPC error on {$method}: {$message}");
        }

        return $payload['result'] ?? null;
    }
}
