<?php

declare(strict_types=1);

namespace App\Domains\Ledger\DTOs;

use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use InvalidArgumentException;

final readonly class LedgerPostingLine
{
    public function __construct(
        public string $accountCode,
        public EntryDirection $direction,
        public AssetCode $assetCode,
        public string $amountBaseUnits,
    ) {
        if (! preg_match('/^[1-9]\d*$/', $this->amountBaseUnits)) {
            throw new InvalidArgumentException("Ledger posting amount must be a positive base-unit integer string, got: {$this->amountBaseUnits}");
        }
    }
}
