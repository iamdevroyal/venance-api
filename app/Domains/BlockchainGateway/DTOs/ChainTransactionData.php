<?php

declare(strict_types=1);

namespace App\Domains\BlockchainGateway\DTOs;

use App\Domains\Ledger\ValueObjects\WeiAmount;

final readonly class ChainTransactionData
{
    public function __construct(
        public string $txHash,
        public int $chainId,
        public string $fromAddress,
        public ?string $toAddress,
        public WeiAmount $value,
        public ?int $blockNumber,
        public ?string $blockHash,
        public ?bool $receiptSucceeded,
        public int $confirmations,
        public string $provider,
    ) {
    }
}
