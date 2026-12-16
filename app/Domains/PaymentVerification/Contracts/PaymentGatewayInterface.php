<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Contracts;

use App\Domains\PaymentVerification\DTOs\PaymentInitResult;
use App\Domains\PaymentVerification\DTOs\PaymentVerifyResult;
use App\Domains\PaymentVerification\DTOs\TransferPayoutResult;

interface PaymentGatewayInterface
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function initializeTransaction(
        string $email,
        int $amountKobo,
        string $reference,
        array $metadata = [],
    ): PaymentInitResult;

    public function verifyTransaction(string $reference): PaymentVerifyResult;

    public function sendNgnPayout(
        string $bankCode,
        string $accountNumber,
        string $accountName,
        int $amountKobo,
        string $reference,
        string $reason,
    ): TransferPayoutResult;

    public function verifyWebhookSignature(string $rawBody, string $signatureHeader): bool;
}
