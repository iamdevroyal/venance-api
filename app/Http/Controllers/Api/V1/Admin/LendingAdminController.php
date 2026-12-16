<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\EarnLending\Models\LiquidationEvent;
use App\Domains\EarnLending\Services\CollateralLoanService;
use App\Domains\EarnLending\Services\LendingConfigService;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LendingAdminController extends Controller
{
    public function __construct(
        private readonly LendingConfigService $config,
        private readonly CollateralLoanService $loans,
    ) {
    }

    public function getConfig(): JsonResponse
    {
        return response()->json(['config' => $this->config->current()]);
    }

    public function updateConfig(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'earn_enabled' => ['sometimes', 'boolean'],
            'loans_enabled' => ['sometimes', 'boolean'],
            'min_kyc_tier' => ['sometimes', 'integer', 'min:0', 'max:3'],
            'initial_ltv_bps' => ['sometimes', 'integer', 'min:1000', 'max:8000'],
            'margin_call_ltv_bps' => ['sometimes', 'integer', 'min:2000', 'max:8500'],
            'liquidation_ltv_bps' => ['sometimes', 'integer', 'min:3000', 'max:9000'],
            'base_apr_bps' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'origination_fee_bps' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'liquidation_penalty_bps' => ['sometimes', 'integer', 'min:0', 'max:2000'],
            'cure_period_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'stale_price_ttl_minutes' => ['sometimes', 'integer', 'min:5', 'max:240'],
            'earn_platform_fee_bps' => ['sometimes', 'integer', 'min:0', 'max:5000'],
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

    public function adjustCapital(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'operation' => ['required', 'string', Rule::in(['deposit', 'withdraw'])],
            'amount_kobo' => ['required', 'integer', 'min:100'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? 'lending_cap_'.uniqid('', true)));

        return response()->json($this->loans->adjustLendingCapital(
            operation: $validated['operation'],
            amountKobo: (int) $validated['amount_kobo'],
            staff: $staff,
            reason: $validated['reason'],
            idempotencyKey: $key,
            request: $request,
        ));
    }

    public function liquidations(Request $request): JsonResponse
    {
        $query = LiquidationEvent::query()
            ->with(['loan.user:id,phone', 'collateralPosition'])
            ->orderByDesc('id');

        $status = trim((string) $request->query('status', ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        return response()->json($query->paginate(25));
    }

    public function approveLiquidation(Request $request, LiquidationEvent $liquidation): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? "liq_exec_{$liquidation->id}"));

        return response()->json([
            'liquidation' => $this->loans->approveAndExecuteLiquidation($liquidation, $staff, $validated['reason'], $key, $request),
        ]);
    }

    public function evaluateHealth(): JsonResponse
    {
        return response()->json($this->loans->evaluateCollateralHealth());
    }

    public function reconcile(): JsonResponse
    {
        return response()->json($this->loans->reconcile());
    }

    public function reconcileOnchain(): JsonResponse
    {
        return response()->json($this->loans->reconcileOnchainCustody());
    }
}
