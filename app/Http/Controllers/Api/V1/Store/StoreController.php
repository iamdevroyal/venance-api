<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Store;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Models\StoreProduct;
use App\Domains\Store\Services\StoreOrderService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class StoreController extends Controller
{
    public function __construct(
        private readonly StoreOrderService $store,
    ) {
    }

    public function catalogue(): JsonResponse
    {
        return response()->json($this->store->catalogue());
    }

    public function createOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:store_products,id'],
            'denomination_kobo' => ['required', 'integer', 'min:100'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'payment_method' => ['required', 'string', 'in:very_escrow,ngn'],
            'recipient_identifier' => ['required', 'string', 'min:4', 'max:160'],
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $product = StoreProduct::query()->findOrFail($validated['product_id']);
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? ''));

        $order = $this->store->createOrder(
            user: $user,
            product: $product,
            denominationKobo: (int) $validated['denomination_kobo'],
            quantity: (int) ($validated['quantity'] ?? 1),
            paymentMethod: $validated['payment_method'],
            recipientIdentifier: $validated['recipient_identifier'],
            idempotencyKey: $key,
        );

        return response()->json(['order' => $order], 201);
    }

    public function orders(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $orders = StoreOrder::query()
            ->where('user_id', $user->id)
            ->with(['product', 'providerTransactions'])
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json($orders);
    }

    public function showOrder(Request $request, StoreOrder $order): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');
        if ((int) $order->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this store order.');
        }

        return response()->json([
            'order' => $order->load(['product', 'providerTransactions']),
        ]);
    }

    public function initializeNgnPayment(Request $request, StoreOrder $order): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        return response()->json([
            'payment' => $this->store->initializeNgnPayment($user, $order),
        ]);
    }

    public function payNgn(Request $request, StoreOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
            'payment_reference' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? ''));

        $updated = $this->store->payWithNgn(
            user: $user,
            order: $order,
            idempotencyKey: $key,
            paymentReference: $validated['payment_reference'] ?? null,
        );

        return response()->json(['order' => $updated]);
    }

    public function submitVeryDepositHash(Request $request, StoreOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'tx_hash' => ['required', 'string', 'size:66'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $updated = $this->store->submitVeryDepositHash($user, $order, $validated['tx_hash']);

        return response()->json(['order' => $updated]);
    }

    public function webhook(Request $request, string $provider): JsonResponse
    {
        $secret = PlatformSettingsCatalog::secret('store_webhook_secret', (string) config('venance.store.webhook_secret', ''));
        if ($secret === '' && app()->environment('production')) {
            throw new HttpException(503, 'Store webhook verification secret is not configured.');
        }

        if ($secret !== '') {
            $signature = (string) $request->header('X-Store-Webhook-Signature', '');
            $expected = hash_hmac('sha256', $request->getContent(), $secret);
            if (! hash_equals($expected, $signature)) {
                throw new HttpException(401, 'Invalid store webhook signature.');
            }
        }

        $validated = $request->validate([
            'request_reference' => ['sometimes', 'string', 'max:64'],
            'provider_transaction_id' => ['sometimes', 'string', 'max:128'],
            'status' => ['required', 'string', 'max:32'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'receipt' => ['sometimes', 'array'],
        ]);

        $updated = $this->store->handleWebhookCallback($provider, $validated);

        return response()->json(['order' => $updated]);
    }
}
