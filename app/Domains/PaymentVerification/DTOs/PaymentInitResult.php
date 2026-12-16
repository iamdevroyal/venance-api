<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\DTOs;

final readonly class PaymentInitResult
{
    public function __construct(
        public string $reference,
        public string $authorizationUrl,
        public string $accessCode,
        public string $provider,
    ) {
    }
}
