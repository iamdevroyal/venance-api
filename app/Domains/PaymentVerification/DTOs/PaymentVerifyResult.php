<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\DTOs;

final readonly class PaymentVerifyResult
{
    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public bool $verified,
        public string $reference,
        public int $amountKobo,
        public string $currency,
        public string $status,
        public array $rawPayload,
    ) {
    }
}
