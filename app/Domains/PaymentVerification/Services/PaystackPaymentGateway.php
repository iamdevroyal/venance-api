<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\PaymentVerification\Contracts\PaymentGatewayInterface;
use App\Domains\PaymentVerification\DTOs\PaymentInitResult;
use App\Domains\PaymentVerification\DTOs\PaymentVerifyResult;
use App\Domains\PaymentVerification\DTOs\TransferPayoutResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaystackPaymentGateway implements PaymentGatewayInterface
{
    public function initializeTransaction(
        string $email,
        int $amountKobo,
        string $reference,
        array $metadata = [],
    ): PaymentInitResult {
        $driver = $this->resolveDriver();

        if ($driver === 'sandbox') {
            return new PaymentInitResult(
                reference: $reference,
                authorizationUrl: "https://checkout.paystack.com/sandbox/{$reference}",
                accessCode: 'SBX_'.strtoupper(Str::random(10)),
                provider: 'sandbox',
            );
        }

        $secret = $this->requireSecretKey();
        $baseUrl = rtrim(PlatformSettingsCatalog::string('paystack_base_url', (string) config('venance.payment.paystack_base_url', 'https://api.paystack.co')), '/');

        $response = Http::timeout(10)
            ->withToken($secret)
            ->acceptJson()
            ->post("{$baseUrl}/transaction/initialize", [
                'email' => $email,
                'amount' => $amountKobo,
                'currency' => 'NGN',
                'reference' => $reference,
                'metadata' => $metadata,
            ]);

        $body = $response->json() ?? [];
        if (! $response->successful() || ($body['status'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'payment' => ['Unable to initialize Paystack NGN checkout: '.((string) ($body['message'] ?? $response->status()))],
            ]);
        }

        return new PaymentInitResult(
            reference: (string) ($body['data']['reference'] ?? $reference),
            authorizationUrl: (string) ($body['data']['authorization_url'] ?? ''),
            accessCode: (string) ($body['data']['access_code'] ?? ''),
            provider: 'paystack',
        );
    }

    public function verifyTransaction(string $reference): PaymentVerifyResult
    {
        $cleanRef = trim($reference);
        if ($cleanRef === '') {
            throw ValidationException::withMessages([
                'payment_reference' => ['Payment reference is required for NGN gateway verification.'],
            ]);
        }

        $driver = $this->resolveDriver();
        if ($driver === 'sandbox') {
            return new PaymentVerifyResult(
                verified: true,
                reference: $cleanRef,
                amountKobo: 0, // Caller must enforce amount when > 0 in sandbox or rely on verified live amount
                currency: 'NGN',
                status: 'success',
                rawPayload: ['mode' => 'sandbox', 'reference' => $cleanRef],
            );
        }

        $secret = $this->requireSecretKey();
        $baseUrl = rtrim(PlatformSettingsCatalog::string('paystack_base_url', (string) config('venance.payment.paystack_base_url', 'https://api.paystack.co')), '/');

        $response = Http::timeout(10)
            ->withToken($secret)
            ->acceptJson()
            ->get("{$baseUrl}/transaction/verify/".rawurlencode($cleanRef));

        $body = $response->json() ?? [];
        if (! $response->successful() || ($body['status'] ?? false) !== true) {
            return new PaymentVerifyResult(
                verified: false,
                reference: $cleanRef,
                amountKobo: 0,
                currency: 'NGN',
                status: 'failed',
                rawPayload: is_array($body) ? $body : [],
            );
        }

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $txStatus = strtolower((string) ($data['status'] ?? ''));
        $currency = strtoupper((string) ($data['currency'] ?? ''));
        $amountKobo = (int) ($data['amount'] ?? 0);

        return new PaymentVerifyResult(
            verified: $txStatus === 'success' && $currency === 'NGN' && $amountKobo > 0,
            reference: (string) ($data['reference'] ?? $cleanRef),
            amountKobo: $amountKobo,
            currency: $currency,
            status: $txStatus,
            rawPayload: $body,
        );
    }

    public function sendNgnPayout(
        string $bankCode,
        string $accountNumber,
        string $accountName,
        int $amountKobo,
        string $reference,
        string $reason,
    ): TransferPayoutResult {
        $driver = $this->resolveDriver();
        $cleanRef = preg_replace('/[^a-z0-9_-]/', '_', strtolower($reference)) ?? strtolower($reference);
        if (strlen($cleanRef) < 16) {
            $cleanRef = str_pad($cleanRef.'_', 16, '0');
        }
        $cleanRef = substr($cleanRef, 0, 50);

        if ($driver === 'sandbox') {
            return new TransferPayoutResult(
                initiated: true,
                reference: $cleanRef,
                transferCode: 'SBX-TRF-'.strtoupper(Str::random(10)),
                status: 'success',
                rawPayload: ['mode' => 'sandbox', 'amount' => $amountKobo, 'bank_code' => $bankCode],
            );
        }

        $secret = $this->requireSecretKey();
        $baseUrl = rtrim(PlatformSettingsCatalog::string('paystack_base_url', (string) config('venance.payment.paystack_base_url', 'https://api.paystack.co')), '/');

        // 1. Register / resolve Paystack NUBAN transfer recipient
        $recipientRes = Http::timeout(10)
            ->withToken($secret)
            ->acceptJson()
            ->post("{$baseUrl}/transferrecipient", [
                'type' => 'nuban',
                'name' => $accountName,
                'account_number' => $accountNumber,
                'bank_code' => $bankCode,
                'currency' => 'NGN',
            ]);

        $recipientBody = $recipientRes->json() ?? [];
        $recipientCode = (string) ($recipientBody['data']['recipient_code'] ?? '');
        if (! $recipientRes->successful() || ($recipientBody['status'] ?? false) !== true || $recipientCode === '') {
            throw ValidationException::withMessages([
                'payout' => ['Unable to register Paystack NGN transfer recipient: '.((string) ($recipientBody['message'] ?? $recipientRes->status()))],
            ]);
        }

        // 2. Initiate deterministic NGN transfer from Paystack balance
        $transferRes = Http::timeout(10)
            ->withToken($secret)
            ->acceptJson()
            ->post("{$baseUrl}/transfer", [
                'source' => 'balance',
                'amount' => $amountKobo,
                'recipient' => $recipientCode,
                'reference' => $cleanRef,
                'reason' => $reason,
            ]);

        $transferBody = $transferRes->json() ?? [];
        if (! $transferRes->successful() || ($transferBody['status'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'payout' => ['Paystack NGN transfer failed: '.((string) ($transferBody['message'] ?? $transferRes->status()))],
            ]);
        }

        $data = is_array($transferBody['data'] ?? null) ? $transferBody['data'] : [];

        return new TransferPayoutResult(
            initiated: true,
            reference: (string) ($data['reference'] ?? $cleanRef),
            transferCode: (string) ($data['transfer_code'] ?? ''),
            status: (string) ($data['status'] ?? 'pending'),
            rawPayload: $transferBody,
        );
    }

    public function verifyWebhookSignature(string $rawBody, string $signatureHeader): bool
    {
        $secret = PlatformSettingsCatalog::secret('paystack_secret_key', (string) config('venance.payment.paystack_secret_key', ''));
        if ($secret === '') {
            return false;
        }

        $cleanSig = strtolower(trim($signatureHeader));
        if ($cleanSig === '') {
            return false;
        }

        $expected = hash_hmac('sha512', $rawBody, $secret);

        return hash_equals($expected, $cleanSig);
    }

    private function resolveDriver(): string
    {
        $driver = strtolower(PlatformSettingsCatalog::string('payment_gateway_driver', (string) config('venance.payment.gateway_driver', 'sandbox')));
        if ($driver !== 'paystack' && app()->environment('production')) {
            throw ValidationException::withMessages([
                'payment' => ['Paystack payment gateway driver is required in production (VENANCE_PAYMENT_GATEWAY_DRIVER=paystack).'],
            ]);
        }

        return $driver;
    }

    private function requireSecretKey(): string
    {
        $secret = PlatformSettingsCatalog::secret('paystack_secret_key', (string) config('venance.payment.paystack_secret_key', ''));
        if ($secret === '') {
            throw ValidationException::withMessages([
                'payment' => ['PAYSTACK_SECRET_KEY is not configured.'],
            ]);
        }

        return $secret;
    }
}
