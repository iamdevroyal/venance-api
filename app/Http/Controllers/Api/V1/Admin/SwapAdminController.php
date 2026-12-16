<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\MarketData\Models\MarketTrade;
use App\Domains\MarketData\Services\MarketDataService;
use App\Domains\Swaps\Contracts\LiquidityProviderInterface;
use App\Domains\Swaps\Models\LiquiditySource;
use App\Domains\Swaps\Services\SwapConfigService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SwapAdminController extends Controller
{
    public function __construct(
        private readonly SwapConfigService $config,
        private readonly LiquidityProviderInterface $liquidity,
        private readonly MarketDataService $marketData,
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
            'quote_ttl_seconds' => ['sometimes', 'integer', 'min:5', 'max:300'],
            'fee_bps' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'min_kyc_tier' => ['sometimes', 'integer', 'min:0', 'max:3'],
            'min_very_wei' => ['sometimes', 'string', 'regex:/^\d+$/'],
            'max_very_wei' => ['sometimes', 'string', 'regex:/^\d+$/'],
            'max_deviation_bps' => ['sometimes', 'integer', 'min:1', 'max:5000'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $reason = $validated['reason'];
        unset($validated['reason']);

        $updated = $this->config->updateSettings($validated, $staff, $reason, $request);

        return response()->json(['config' => $updated]);
    }

    public function listLiquidity(): JsonResponse
    {
        $sources = LiquiditySource::query()->orderBy('id')->get();

        return response()->json([
            'sources' => $sources,
            'reconciliation' => $this->liquidity->reconcileInventory(),
        ]);
    }

    public function adjustLiquidity(Request $request, LiquiditySource $source): JsonResponse
    {
        $validated = $request->validate([
            'operation' => ['required', 'string', Rule::in(['deposit', 'withdraw', 'set_rate'])],
            'amount_base_units' => ['required_unless:operation,set_rate', 'string', 'regex:/^\d+$/'],
            'indicative_rate_kobo_per_very' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? 'staff_adj_'.uniqid('', true)));

        $updated = $this->liquidity->adjustInventory(
            source: $source,
            operation: $validated['operation'],
            amountBaseUnits: (string) ($validated['amount_base_units'] ?? '0'),
            indicativeRateKoboPerVery: isset($validated['indicative_rate_kobo_per_very'])
                ? (int) $validated['indicative_rate_kobo_per_very']
                : null,
            staff: $staff,
            reason: $validated['reason'],
            idempotencyKey: $key,
            request: $request,
        );

        return response()->json(['source' => $updated]);
    }

    public function reconcile(): JsonResponse
    {
        return response()->json($this->liquidity->reconcileInventory());
    }

    public function marketTrades(Request $request): JsonResponse
    {
        $query = MarketTrade::query()->orderByDesc('id');
        $valid = $request->query('valid');
        if ($valid === 'true' || $valid === '1') {
            $query->where('is_valid_for_index', true);
        } elseif ($valid === 'false' || $valid === '0') {
            $query->where('is_valid_for_index', false);
        }

        return response()->json($query->paginate(25));
    }

    public function invalidateMarketTrade(Request $request, MarketTrade $trade): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $updated = $this->marketData->invalidateTrade($trade, $staff, $validated['reason'], $request);

        return response()->json(['trade' => $updated]);
    }
}
