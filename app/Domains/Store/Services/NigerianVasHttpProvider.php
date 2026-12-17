<?php

declare(strict_types=1);

namespace App\Domains\Store\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\Store\Contracts\StoreProviderInterface;
use App\Domains\Store\DTOs\ProviderPurchaseResult;
use App\Domains\Store\DTOs\StoreAvailabilityResult;
use App\Domains\Store\Models\ProviderTransaction;
use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Models\StoreProduct;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class NigerianVasHttpProvider implements StoreProviderInterface
{
    public function checkAvailability(StoreProduct $product, int $denominationKobo): StoreAvailabilityResult
    {
        if (! $product->is_active) {
            return new StoreAvailabilityResult(false, $denominationKobo, 'Product is inactive.');
        }

        if ($product->denomination_type === 'fixed') {
            $fixed = (int) ($product->fixed_amount_kobo ?? 0);
            if ($fixed <= 0 || $denominationKobo !== $fixed) {
                return new StoreAvailabilityResult(false, $fixed, 'Invalid fixed product denomination.');
            }
        } elseif ($denominationKobo < $product->min_amount_kobo || $denominationKobo > $product->max_amount_kobo) {
            return new StoreAvailabilityResult(false, $denominationKobo, 'Requested denomination is outside product limits.');
        }

        return new StoreAvailabilityResult(true, $denominationKobo);
    }

    public function purchase(StoreOrder $order, StoreProduct $product, string $requestReference): ProviderPurchaseResult
    {
        $driver = strtolower(PlatformSettingsCatalog::string('store_provider_driver', (string) config('venance.store.provider_driver', 'sandbox')));

        if ($driver === 'sandbox') {
            return new ProviderPurchaseResult(
                status: 'succeeded',
                providerTransactionId: strtoupper($product->provider_code).'-SBX-'.strtoupper(Str::random(10)),
                httpStatus: 200,
                rawPayload: [
                    'mode' => 'sandbox',
                    'request_reference' => $requestReference,
                    'product_code' => $product->code,
                    'recipient' => $order->recipient_identifier,
                    'amount_kobo' => $order->subtotal_kobo,
                ],
                receiptData: [
                    'provider' => $product->provider_code,
                    'product' => $product->name,
                    'recipient' => $order->recipient_identifier,
                    'voucher_or_token' => $product->category === 'gift_card'
                        ? 'VNC-GC-'.strtoupper(Str::random(12))
                        : null,
                    'delivered_at' => now()->toIso8601String(),
                ],
            );
        }

        $timeout = max(3, PlatformSettingsCatalog::int('store_timeout_seconds', (int) config('venance.store.timeout_seconds', 15)));

        try {
            if ($product->provider_code === 'reloadly') {
                return $this->purchaseReloadly($order, $product, $requestReference, $timeout);
            }

            return $this->purchaseVtpass($order, $product, $requestReference, $timeout);
        } catch (ConnectionException $e) {
            return new ProviderPurchaseResult(
                status: 'timeout',
                providerTransactionId: null,
                httpStatus: 504,
                rawPayload: ['exception' => $e->getMessage()],
                errorMessage: 'VAS provider request timed out; awaiting reconciliation status query.',
            );
        }
    }

    public function queryTransaction(ProviderTransaction $transaction, StoreOrder $order): ProviderPurchaseResult
    {
        $driver = strtolower(PlatformSettingsCatalog::string('store_provider_driver', (string) config('venance.store.provider_driver', 'sandbox')));
        if ($driver === 'sandbox') {
            return new ProviderPurchaseResult(
                status: 'succeeded',
                providerTransactionId: $transaction->provider_transaction_id ?: 'SBX-REQUERY-'.strtoupper(Str::random(8)),
                httpStatus: 200,
                rawPayload: ['mode' => 'sandbox_requery', 'request_reference' => $transaction->request_reference],
                receiptData: [
                    'provider' => $transaction->provider_code,
                    'request_reference' => $transaction->request_reference,
                    'delivered_at' => now()->toIso8601String(),
                ],
            );
        }

        $timeout = max(3, PlatformSettingsCatalog::int('store_timeout_seconds', (int) config('venance.store.timeout_seconds', 15)));

        try {
            if ($transaction->provider_code === 'reloadly') {
                $baseUrl = rtrim(PlatformSettingsCatalog::string('store_reloadly_base_url', (string) config('venance.store.reloadly.base_url', 'https://topups-sandbox.reloadly.com')), '/');
                $token = $this->getReloadlyToken($baseUrl, $timeout);
                $response = Http::timeout($timeout)
                    ->withToken($token)
                    ->acceptJson()
                    ->get("{$baseUrl}/topups/reports/transactions/{$transaction->provider_transaction_id}");

                $body = $response->json() ?? [];
                $status = strtoupper((string) ($body['status'] ?? ''));

                return new ProviderPurchaseResult(
                    status: match ($status) {
                        'SUCCESSFUL' => 'succeeded',
                        'FAILED', 'REFUNDED' => 'failed',
                        default => 'timeout',
                    },
                    providerTransactionId: (string) ($body['transactionId'] ?? $transaction->provider_transaction_id ?? ''),
                    httpStatus: $response->status(),
                    rawPayload: is_array($body) ? $body : [],
                );
            }

            $baseUrl = rtrim(PlatformSettingsCatalog::string('store_vtpass_base_url', (string) config('venance.store.vtpass.base_url', 'https://sandbox.vtpass.com/api')), '/');
            $response = Http::timeout($timeout)
                ->withHeaders([
                    'api-key' => PlatformSettingsCatalog::secret('store_vtpass_api_key', (string) config('venance.store.vtpass.api_key', '')),
                    'secret-key' => PlatformSettingsCatalog::secret('store_vtpass_secret_key', (string) config('venance.store.vtpass.secret_key', '')),
                ])
                ->post("{$baseUrl}/requery", [
                    'request_id' => $transaction->request_reference,
                ]);

            $body = $response->json() ?? [];
            $code = (string) ($body['code'] ?? '');
            $txStatus = strtolower((string) ($body['content']['transactions']['status'] ?? ''));

            $mapped = match (true) {
                $code === '000' && $txStatus === 'delivered' => 'succeeded',
                in_array($code, ['016', '011', '012', '014', '020'], true) || $txStatus === 'failed' => 'failed',
                default => 'timeout',
            };

            return new ProviderPurchaseResult(
                status: $mapped,
                providerTransactionId: (string) ($body['content']['transactions']['transactionId'] ?? $transaction->provider_transaction_id ?? ''),
                httpStatus: $response->status(),
                rawPayload: is_array($body) ? $body : [],
            );
        } catch (ConnectionException $e) {
            return new ProviderPurchaseResult(
                status: 'timeout',
                providerTransactionId: $transaction->provider_transaction_id,
                httpStatus: 504,
                rawPayload: ['exception' => $e->getMessage()],
                errorMessage: 'VAS requery timed out.',
            );
        }
    }

    private function purchaseVtpass(StoreOrder $order, StoreProduct $product, string $requestReference, int $timeout): ProviderPurchaseResult
    {
        $baseUrl = rtrim(PlatformSettingsCatalog::string('store_vtpass_base_url', (string) config('venance.store.vtpass.base_url', 'https://sandbox.vtpass.com/api')), '/');
        $amountNgn = (int) bcdiv((string) $order->subtotal_kobo, '100', 0);

        $payload = [
            'request_id' => $requestReference,
            'serviceID' => $product->provider_product_code,
            'billersCode' => $order->recipient_identifier,
            'phone' => $order->recipient_identifier,
            'amount' => $amountNgn,
        ];

        $variation = $product->metadata['variation_code'] ?? null;
        if ($variation !== null && $product->category === 'data') {
            $payload['variation_code'] = $variation;
        }

        $response = Http::timeout($timeout)
            ->withHeaders([
                'api-key' => PlatformSettingsCatalog::secret('store_vtpass_api_key', (string) config('venance.store.vtpass.api_key', '')),
                'secret-key' => PlatformSettingsCatalog::secret('store_vtpass_secret_key', (string) config('venance.store.vtpass.secret_key', '')),
            ])
            ->post("{$baseUrl}/pay", $payload);

        $body = $response->json() ?? [];
        $code = (string) ($body['code'] ?? '');
        $txStatus = strtolower((string) ($body['content']['transactions']['status'] ?? ''));

        $mapped = match (true) {
            $code === '000' && in_array($txStatus, ['delivered', ''], true) => 'succeeded',
            in_array($code, ['016', '011', '012', '014', '020', '030'], true) || $txStatus === 'failed' => 'failed',
            default => 'timeout',
        };

        return new ProviderPurchaseResult(
            status: $mapped,
            providerTransactionId: isset($body['content']['transactions']['transactionId'])
                ? (string) $body['content']['transactions']['transactionId']
                : null,
            httpStatus: $response->status(),
            rawPayload: is_array($body) ? $body : [],
            errorMessage: $mapped === 'failed' ? (string) ($body['response_description'] ?? 'VTpass transaction failed.') : null,
            receiptData: $mapped === 'succeeded' ? [
                'provider' => 'vtpass',
                'token' => $body['purchased_code'] ?? null,
                'delivered_at' => now()->toIso8601String(),
            ] : null,
        );
    }

    private function purchaseReloadly(StoreOrder $order, StoreProduct $product, string $requestReference, int $timeout): ProviderPurchaseResult
    {
        $baseUrl = rtrim(PlatformSettingsCatalog::string('store_reloadly_base_url', (string) config('venance.store.reloadly.base_url', 'https://topups-sandbox.reloadly.com')), '/');
        $amountNgn = bcdiv((string) $order->subtotal_kobo, '100', 2);
        $token = $this->getReloadlyToken($baseUrl, $timeout);

        $response = Http::timeout($timeout)
            ->withToken($token)
            ->acceptJson()
            ->post("{$baseUrl}/topups", [
                'customIdentifier' => $requestReference,
                'operatorId' => $product->provider_product_code,
                'amount' => $amountNgn,
                'recipientPhone' => [
                    'countryCode' => $product->country_code,
                    'number' => $order->recipient_identifier,
                ],
                'recipientEmail' => str_contains($order->recipient_identifier, '@') ? $order->recipient_identifier : null,
            ]);

        $body = $response->json() ?? [];
        $status = strtoupper((string) ($body['status'] ?? ''));

        $mapped = match (true) {
            $response->successful() && in_array($status, ['SUCCESSFUL', ''], true) => 'succeeded',
            $response->status() >= 400 && $response->status() < 500 || $status === 'FAILED' => 'failed',
            default => 'timeout',
        };

        return new ProviderPurchaseResult(
            status: $mapped,
            providerTransactionId: isset($body['transactionId']) ? (string) $body['transactionId'] : null,
            httpStatus: $response->status(),
            rawPayload: is_array($body) ? $body : [],
            errorMessage: $mapped === 'failed' ? (string) ($body['message'] ?? 'Reloadly transaction failed.') : null,
            receiptData: $mapped === 'succeeded' ? [
                'provider' => 'reloadly',
                'pin_detail' => $body['pinDetail'] ?? null,
                'delivered_at' => now()->toIso8601String(),
            ] : null,
        );
    }

    private function getReloadlyToken(string $audienceUrl, int $timeout): string
    {
        $cacheKey = 'store:reloadly:token:'.sha1($audienceUrl);

        return (string) Cache::remember($cacheKey, 3000, function () use ($audienceUrl, $timeout): string {
            $clientId = PlatformSettingsCatalog::secret('store_reloadly_client_id', (string) config('venance.store.reloadly.client_id', ''));
            $clientSecret = PlatformSettingsCatalog::secret('store_reloadly_client_secret', (string) config('venance.store.reloadly.client_secret', ''));

            if ($clientId === '' || $clientSecret === '') {
                return '';
            }

            $res = Http::timeout($timeout)
                ->acceptJson()
                ->post('https://auth.reloadly.com/oauth/token', [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'grant_type' => 'client_credentials',
                    'audience' => $audienceUrl,
                ]);

            return (string) ($res->json('access_token') ?? '');
        });
    }
}
