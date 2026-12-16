<?php

declare(strict_types=1);

namespace App\Domains\BlockchainGateway\Contracts;

use App\Domains\BlockchainGateway\DTOs\BalanceReadResult;
use App\Domains\BlockchainGateway\DTOs\ChainTransactionData;

interface BlockchainGatewayInterface
{
    public function assertChainId(): int;

    public function getHeadBlockNumber(): int;

    public function getNativeBalance(string $address): BalanceReadResult;

    public function getTransactionDetails(string $txHash): ?ChainTransactionData;

    public function getBlockHash(int $blockNumber): ?string;
}
