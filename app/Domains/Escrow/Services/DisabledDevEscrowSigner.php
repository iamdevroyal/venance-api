<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Services;

use App\Domains\Escrow\Contracts\EscrowSignerInterface;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use RuntimeException;

/**
 * Safe default binding ensuring no escrow signing key is ever stored in dev or source code.
 */
class DisabledDevEscrowSigner implements EscrowSignerInterface
{
    public function sendNativeVery(string $destinationAddress, WeiAmount $amount, string $idempotencyKey): array
    {
        throw new RuntimeException('Escrow signing adapter is not configured in this environment.');
    }
}
