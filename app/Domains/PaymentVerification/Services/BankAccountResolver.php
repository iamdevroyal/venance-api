<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\PaymentVerification\Contracts\BankAccountResolverInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

class BankAccountResolver implements BankAccountResolverInterface
{
    public function resolveAccountName(string $bankCode, string $accountNumber, ?string $declaredName = null): string
    {
        $driver = strtolower(PlatformSettingsCatalog::string('payment_bank_resolver_driver', (string) config('venance.payment.bank_resolver_driver', 'local')));
        $secret = trim(PlatformSettingsCatalog::secret('paystack_secret_key', (string) config('venance.payment.paystack_secret_key', '')));

        if ($driver === 'paystack' || ($secret !== '' && ! app()->runningUnitTests())) {
            if ($secret === '') {
                throw ValidationException::withMessages([
                    'account_number' => ['Bank verification provider is not configured.'],
                ]);
            }

            $baseUrl = rtrim(PlatformSettingsCatalog::string('paystack_base_url', (string) config('venance.payment.paystack_base_url', 'https://api.paystack.co')), '/');
            $response = Http::timeout(8)
                ->withToken($secret)
                ->acceptJson()
                ->get("{$baseUrl}/bank/resolve", [
                    'account_number' => $accountNumber,
                    'bank_code' => $bankCode,
                ]);

            if (! $response->successful() || ! ($response->json('status') === true)) {
                throw ValidationException::withMessages([
                    'account_number' => [(string) ($response->json('message') ?? 'Unable to verify Nigerian bank account details with bank resolver.')],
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

        $baseUrl = rtrim(PlatformSettingsCatalog::string('paystack_base_url', (string) config('venance.payment.paystack_base_url', 'https://api.paystack.co')), '/');
        $secret = trim(PlatformSettingsCatalog::secret('paystack_secret_key', (string) config('venance.payment.paystack_secret_key', '')));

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

    public function resolveAccountPreview(string $bankCode, string $accountNumber): array
    {
        $cleanBank = trim($bankCode);
        $cleanAcct = trim($accountNumber);
        $secret = trim(PlatformSettingsCatalog::secret('paystack_secret_key', (string) config('venance.payment.paystack_secret_key', '')));

        if ($secret === '') {
            return [
                'resolved' => false,
                'account_name' => null,
                'source' => 'manual',
                'message' => 'Enter your legal account holder name matching your KYC profile.',
            ];
        }

        $baseUrl = rtrim(PlatformSettingsCatalog::string('paystack_base_url', (string) config('venance.payment.paystack_base_url', 'https://api.paystack.co')), '/');

        try {
            $response = Http::timeout(8)
                ->withToken($secret)
                ->acceptJson()
                ->get("{$baseUrl}/bank/resolve", [
                    'account_number' => $cleanAcct,
                    'bank_code' => $cleanBank,
                ]);
        } catch (Throwable) {
            return [
                'resolved' => false,
                'account_name' => null,
                'source' => 'unavailable',
                'message' => 'Automatic bank name lookup is temporarily unreachable. Enter your legal account name manually.',
            ];
        }

        $payload = $response->json() ?? [];
        if ($response->status() === 401 || $response->status() === 403) {
            return [
                'resolved' => false,
                'account_name' => null,
                'source' => 'unavailable',
                'message' => 'Bank verification service credentials need attention. Enter your legal account name manually.',
            ];
        }

        if (! $response->successful() || ($payload['status'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'account_number' => [(string) ($payload['message'] ?? 'Could not resolve this 10-digit account number for the selected bank.')],
            ]);
        }

        $resolvedName = trim((string) ($payload['data']['account_name'] ?? ''));
        if ($resolvedName === '') {
            throw ValidationException::withMessages([
                'account_number' => ['Bank lookup returned an empty account holder name.'],
            ]);
        }

        return [
            'resolved' => true,
            'account_name' => $resolvedName,
            'source' => 'paystack',
            'message' => null,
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
