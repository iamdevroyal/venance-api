<?php

declare(strict_types=1);

namespace App\Domains\Store\DTOs;

final readonly class ProviderPurchaseResult
{
    /**
     * @param  array<string, mixed>  $rawPayload
     * @param  array<string, mixed>|null  $receiptData
     */
    public function __construct(
        public string $status, // succeeded | failed | timeout | pending
        public ?string $providerTransactionId,
        public int $httpStatus,
        public array $rawPayload,
        public ?string $errorMessage = null,
        public ?array $receiptData = null,
    ) {
    }
}
