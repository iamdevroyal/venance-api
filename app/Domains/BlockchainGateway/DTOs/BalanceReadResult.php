<?php

declare(strict_types=1);

namespace App\Domains\BlockchainGateway\DTOs;

use App\Domains\Ledger\ValueObjects\WeiAmount;

final readonly class BalanceReadResult
{
    public function __construct(
        public WeiAmount $balance,
        public ?int $blockNumber,
        public string $provider,
    ) {
    }
}
