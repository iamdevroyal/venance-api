<?php

declare(strict_types=1);

namespace App\Domains\Store\DTOs;

final readonly class StoreAvailabilityResult
{
    public function __construct(
        public bool $available,
        public int $unitPriceKobo,
        public ?string $reason = null,
    ) {
    }
}
