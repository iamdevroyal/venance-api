<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Contracts;

use App\Domains\Ledger\ValueObjects\WeiAmount;

/**
 * Abstraction for out-of-band escrow signing (KMS / HSM / remote signer in production).
 */
interface EscrowSignerInterface
{
    /**
     * Sign and broadcast a native VERY transfer from the shared escrow wallet.
     *
     * @return array{tx_hash: string, gas_cost_wei: string}
     */
    public function sendNativeVery(string $destinationAddress, WeiAmount $amount, string $idempotencyKey): array;
}
