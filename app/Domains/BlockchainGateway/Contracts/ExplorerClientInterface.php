<?php

declare(strict_types=1);

namespace App\Domains\BlockchainGateway\Contracts;

interface ExplorerClientInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function getAddressDetails(string $address): ?array;

    /**
     * @param  array<string, mixed>|null  $cursor
     * @return array<string, mixed>
     */
    public function getAddressTransactions(string $address, ?array $cursor = null): array;

    /**
     * @param  array<int, string>  $addresses
     * @return array<int, array{account: string, balance: string, stale: bool}>
     */
    public function getMultiBalances(array $addresses): array;

    /**
     * @return array<string, mixed>|null
     */
    public function getTransactionInfo(string $txHash): ?array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getPendingTransactions(string $address): array;
}
