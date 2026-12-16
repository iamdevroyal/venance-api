<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Services;

use App\Domains\PaymentVerification\Contracts\BankAccountResolverInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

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

    public function listNigerianBanks(): array
    {
        $cached = Cache::get('venance:paystack:ngn_banks:v1');
        if (is_array($cached) && ! empty($cached['banks'])) {
            return $cached;
        }

        if (app()->runningUnitTests()) {
            return [
                'banks' => $this->fallbackBanks(),
                'source' => 'testing_fallback',
            ];
        }

        $baseUrl = rtrim((string) config('venance.payment.paystack_base_url', 'https://api.paystack.co'), '/');
        $secret = trim((string) config('venance.payment.paystack_secret_key', ''));

        try {
            $request = Http::timeout(8)->acceptJson();
            if ($secret !== '') {
                $request = $request->withToken($secret);
            }

            $response = $request->get("{$baseUrl}/bank", [
                'country' => 'nigeria',
                'perPage' => 100,
                'use_cursor' => 'false',
            ]);

            $payload = $response->json();
            if ($response->successful() && ($payload['status'] ?? false) === true && is_array($payload['data'] ?? null)) {
                $seenCodes = [];
                $banks = [];
                foreach ($payload['data'] as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    if (($row['active'] ?? true) !== true || ($row['is_deleted'] ?? false) === true) {
                        continue;
                    }
                    $code = trim((string) ($row['code'] ?? ''));
                    $name = trim((string) ($row['name'] ?? ''));
                    if ($code === '' || $name === '' || isset($seenCodes[$code])) {
                        continue;
                    }
                    $seenCodes[$code] = true;
                    $banks[] = [
                        'code' => $code,
                        'name' => $name,
                        'slug' => isset($row['slug']) ? (string) $row['slug'] : null,
                        'type' => isset($row['type']) ? (string) $row['type'] : null,
                    ];
                }

                if ($banks !== []) {
                    usort($banks, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
                    $result = ['banks' => $banks, 'source' => 'paystack'];
                    Cache::put('venance:paystack:ngn_banks:v1', $result, now()->addHours(6));

                    return $result;
                }
            }
        } catch (Throwable) {
            // Fall through cleanly if upstream Paystack directory is temporarily unreachable.
        }

        return [
            'banks' => $this->fallbackBanks(),
            'source' => 'fallback',
        ];
    }

    /**
     * @return list<array{code: string, name: string, slug: string|null, type: string|null}>
     */
    private function fallbackBanks(): array
    {
        return [
            ['code' => '044', 'name' => 'Access Bank', 'slug' => 'access-bank', 'type' => 'nuban'],
            ['code' => '050', 'name' => 'Ecobank Nigeria', 'slug' => 'ecobank-nigeria', 'type' => 'nuban'],
            ['code' => '070', 'name' => 'Fidelity Bank', 'slug' => 'fidelity-bank', 'type' => 'nuban'],
            ['code' => '011', 'name' => 'First Bank of Nigeria', 'slug' => 'first-bank-of-nigeria', 'type' => 'nuban'],
            ['code' => '214', 'name' => 'First City Monument Bank', 'slug' => 'fcmb', 'type' => 'nuban'],
            ['code' => '058', 'name' => 'Guaranty Trust Bank', 'slug' => 'guaranty-trust-bank', 'type' => 'nuban'],
            ['code' => '50211', 'name' => 'Kuda Bank', 'slug' => 'kuda-bank', 'type' => 'nuban'],
            ['code' => '999992', 'name' => 'OPay Digital Services Limited (OPay)', 'slug' => 'paycom', 'type' => 'nuban'],
            ['code' => '999991', 'name' => 'PalmPay', 'slug' => 'palmpay', 'type' => 'nuban'],
            ['code' => '033', 'name' => 'United Bank For Africa', 'slug' => 'united-bank-for-africa', 'type' => 'nuban'],
            ['code' => '035', 'name' => 'Wema Bank', 'slug' => 'wema-bank', 'type' => 'nuban'],
            ['code' => '057', 'name' => 'Zenith Bank', 'slug' => 'zenith-bank', 'type' => 'nuban'],
        ];
    }
}
