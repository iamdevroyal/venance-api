<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Services;

use App\Domains\PaymentVerification\Contracts\BankAccountResolverInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class BankAccountResolver implements BankAccountResolverInterface
{
    public function resolveAccountName(string $bankCode, string $accountNumber, ?string $declaredName = null): string
    {
        $driver = (string) config('venance.payment.bank_resolver_driver', 'local');

        if ($driver === 'paystack') {
            $secret = (string) config('venance.payment.paystack_secret_key', '');
            if ($secret === '') {
                throw ValidationException::withMessages([
                    'account_number' => ['Bank verification provider is not configured.'],
                ]);
            }

            $response = Http::timeout(8)
                ->withToken($secret)
                ->acceptJson()
                ->get('https://api.paystack.co/bank/resolve', [
                    'account_number' => $accountNumber,
                    'bank_code' => $bankCode,
                ]);

            if (! $response->successful() || ! ($response->json('status') === true)) {
                throw ValidationException::withMessages([
                    'account_number' => ['Unable to verify Nigerian bank account details with bank resolver.'],
                ]);
            }

            $resolved = (string) ($response->json('data.account_name') ?? '');
            if (trim($resolved) === '') {
                throw ValidationException::withMessages([
                    'account_number' => ['Bank resolver returned an empty account name.'],
                ]);
            }

            return trim($resolved);
        }

        if (app()->environment('production')) {
            throw ValidationException::withMessages([
                'account_number' => ['A verified NIBSS/payment-partner bank account resolver is required in production.'],
            ]);
        }

        if ($declaredName === null || trim($declaredName) === '') {
            throw ValidationException::withMessages([
                'account_name' => ['Account name is required in local development mode.'],
            ]);
        }

        return trim($declaredName);
    }
}
