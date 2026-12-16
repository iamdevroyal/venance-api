<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Contracts;

interface BankAccountResolverInterface
{
    /**
     * Resolve the authoritative bank account holder name for a Nigerian NUBAN account.
     */
    public function resolveAccountName(string $bankCode, string $accountNumber, ?string $declaredName = null): string;

    /**
     * Fetch active Nigerian commercial/microfinance banks for NGN payout setup.
     *
     * @return array{banks: list<array{code: string, name: string, slug: string|null, type: string|null}>, source: string}
     */
    public function listNigerianBanks(): array;
}
