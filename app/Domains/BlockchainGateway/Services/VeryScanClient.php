<?php

declare(strict_types=1);

namespace App\Domains\BlockchainGateway\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\ExplorerClientInterface;
use App\Domains\BlockchainGateway\Exceptions\BlockchainGatewayException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Secondary VeryScan Blockscout API adapter (never sole escrow truth).
 */
class VeryScanClient implements ExplorerClientInterface
{
    public function getAddressDetails(string $address): ?array
    {
        $response = $this->get('/api/v2/addresses/'.strtolower($address));
        if ($response === null) {
            return null;
        }

        return $response;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getNetworkStats(): ?array
    {
        return $this->get('/api/v2/stats');
    }

    public function getAddressTransactions(string $address, ?array $cursor = null): array
    {
        $query = $cursor ?? [];
        $data = $this->get('/api/v2/addresses/'.strtolower($address).'/transactions', $query);

        return is_array($data) ? $data : ['items' => [], 'next_page_params' => null];
    }

    public function getMultiBalances(array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }

        $normalized = array_map(static fn (string $addr): string => strtolower($addr), $addresses);
        $data = $this->get('/api', [
            'module' => 'account',
            'action' => 'balancemulti',
            'address' => implode(',', $normalized),
        ]);

        if (! is_array($data) || ($data['status'] ?? null) !== '1' || ! is_array($data['result'] ?? null)) {
            return [];
        }

        $rows = [];
        foreach ($data['result'] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $rows[] = [
                'account' => strtolower((string) ($item['account'] ?? '')),
                'balance' => (string) ($item['balance'] ?? '0'),
                'stale' => (bool) ($item['stale'] ?? false),
            ];
        }

        return $rows;
    }

    public function getTransactionInfo(string $txHash): ?array
    {
        return $this->get('/api/v2/transactions/'.strtolower($txHash));
    }

    public function getPendingTransactions(string $address): array
    {
        $data = $this->get('/api', [
            'module' => 'account',
            'action' => 'pendingtxlist',
            'address' => strtolower($address),
        ]);

        if (! is_array($data) || ($data['status'] ?? null) !== '1' || ! is_array($data['result'] ?? null)) {
            return [];
        }

        return array_values(array_filter($data['result'], 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    private function get(string $path, array $query = []): ?array
    {
        $baseUrl = rtrim(PlatformSettingsCatalog::string('verychain_veryscan_base_url', (string) config('verychain.veryscan_base_url', 'https://www.veryscan.io')), '/');
        $timeout = max(2, PlatformSettingsCatalog::int('verychain_veryscan_timeout_seconds', (int) config('verychain.veryscan_timeout_seconds', 8)));

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->get($baseUrl.$path, $query);
        } catch (ConnectionException $e) {
            throw new BlockchainGatewayException("VeryScan connection failure on {$path}: {$e->getMessage()}", 0, $e);
        }

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw new BlockchainGatewayException("VeryScan HTTP {$response->status()} on {$path}.");
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : null;
    }
}
