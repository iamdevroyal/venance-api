<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Models\StoreProduct;
use App\Domains\Store\Services\StoreConfigService;
use App\Domains\Store\Services\StoreOrderService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StoreAdminController extends Controller
{
    public function __construct(
        private readonly StoreConfigService $config,
        private readonly StoreOrderService $store,
    ) {
    }

    public function getConfig(): JsonResponse
    {
        return response()->json(['config' => $this->config->current()]);
    }

    public function updateConfig(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'fee_bps' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'min_kyc_tier' => ['sometimes', 'integer', 'min:0', 'max:3'],
            'payment_ttl_minutes' => ['sometimes', 'integer', 'min:5', 'max:120'],
            'max_order_kobo' => ['sometimes', 'integer', 'min:10000', 'max:500000000'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $reason = $validated['reason'];
        unset($validated['reason']);

        return response()->json([
            'config' => $this->config->updateSettings($validated, $staff, $reason, $request),
        ]);
    }

    public function upsertProduct(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'provider_code' => ['required', 'string', Rule::in(['vtpass', 'reloadly', 'sandbox'])],
            'provider_product_code' => ['required', 'string', 'max:96'],
            'category' => ['required', 'string', Rule::in(['airtime', 'data', 'gift_card', 'digital'])],
            'name' => ['required', 'string', 'max:160'],
            'denomination_type' => ['required', 'string', Rule::in(['fixed', 'range'])],
            'min_amount_kobo' => ['required', 'integer', 'min:100'],
            'max_amount_kobo' => ['required', 'integer', 'gte:min_amount_kobo'],
            'fixed_amount_kobo' => ['sometimes', 'nullable', 'integer', 'min:100'],
            'accepts_very' => ['sometimes', 'boolean'],
            'accepts_ngn' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $product = StoreProduct::query()->updateOrCreate(
            ['code' => $validated['code']],
            $validated,
        );

        return response()->json(['product' => $product], 201);
    }

    public function adjustFloat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'operation' => ['required', 'string', Rule::in(['deposit', 'withdraw'])],
            'amount_kobo' => ['required', 'integer', 'min:100'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? 'store_float_'.uniqid('', true)));

        $result = $this->store->adjustProviderFloat(
            operation: $validated['operation'],
            amountKobo: (int) $validated['amount_kobo'],
            staff: $staff,
            reason: $validated['reason'],
            idempotencyKey: $key,
            request: $request,
        );

        return response()->json($result);
    }

    public function products(): JsonResponse
    {
        $products = StoreProduct::query()
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        return response()->json(['products' => $products]);
    }

    public function orders(Request $request): JsonResponse
    {
        $query = StoreOrder::query()
            ->with('product:id,code,name,category')
            ->orderByDesc('id');

        $status = trim((string) $request->query('status', ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        return response()->json($query->paginate(25));
    }

    public function requeryOrder(StoreOrder $order): JsonResponse
    {
        return response()->json(['order' => $this->store->reconcileTimeoutTransaction($order)]);
    }

    public function refundOrder(Request $request, StoreOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? "store_refund_{$order->id}"));

        return response()->json([
            'order' => $this->store->processRefund($order, $staff, $validated['reason'], $key, $request),
        ]);
    }

    public function reconcile(): JsonResponse
    {
        return response()->json($this->store->reconcile());
    }
}
