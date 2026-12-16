<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\DTOs;

final readonly class TransferPayoutResult
{
    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public bool $initiated,
        public string $reference,
        public string $transferCode,
        public string $status,
        public array $rawPayload,
    ) {
    }
}
