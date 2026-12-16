<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Contracts;

interface BankAccountResolverInterface
{
    /**
     * Resolve the authoritative bank account holder name for a Nigerian NUBAN account.
     */
    public function resolveAccountName(string $bankCode, string $accountNumber, ?string $declaredName = null): string;
}
