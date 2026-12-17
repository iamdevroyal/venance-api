<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\EarnLending\Models\CollateralPosition;
use App\Domains\EarnLending\Models\LendingPool;
use App\Domains\EarnLending\Models\LendingPosition;
use App\Domains\EarnLending\Models\LiquidationEvent;
use App\Domains\EarnLending\Models\Loan;
use App\Domains\EarnLending\Services\CollateralLoanService;
use App\Domains\EarnLending\Services\EarnPoolService;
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
        private readonly EarnPoolService $earn,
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
            'min_loan_ngn_kobo' => ['sometimes', 'integer', 'min:100'],
            'max_loan_ngn_kobo' => ['sometimes', 'integer', 'min:100'],
            'fallback_rate_kobo_per_very' => ['sometimes', 'integer', 'min:0'],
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

    public function pools(): JsonResponse
    {
        return response()->json(['pools' => LendingPool::query()->orderBy('id')->get()]);
    }

    public function updatePool(Request $request, LendingPool $pool): JsonResponse
    {
        $validated = $request->validate([
            'base_apr_bps' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'utilization_multiplier_bps' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'platform_fee_bps' => ['sometimes', 'integer', 'min:0', 'max:5000'],
            'capacity_wei' => ['sometimes', 'regex:/^\d+$/'],
            'min_deposit_wei' => ['sometimes', 'regex:/^\d+$/'],
            'max_user_concentration_bps' => ['sometimes', 'integer', 'min:100', 'max:10000'],
            'lockup_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'is_active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $reason = $validated['reason'];
        unset($validated['reason']);

        return response()->json([
            'pool' => $this->earn->updatePool($pool, $validated, $staff, $reason, $request),
        ]);
    }

    public function adjustEarnReserve(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'operation' => ['required', 'string', Rule::in(['deposit', 'withdraw'])],
            'amount_wei' => ['required', 'regex:/^[1-9]\d*$/'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? 'earn_res_'.uniqid('', true)));

        return response()->json($this->earn->adjustTreasuryYieldReserve(
            operation: $validated['operation'],
            amountWei: $validated['amount_wei'],
            staff: $staff,
            reason: $validated['reason'],
            idempotencyKey: $key,
            request: $request,
        ));
    }

    public function accrueEarnYield(Request $request): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        return response()->json($this->earn->accrueDailyTreasuryYield((int) $staff->id));
    }

    public function earnWithdrawals(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $query = LendingPosition::query()->with(['pool', 'user:id,phone'])->orderByDesc('id');
        if ($status !== '') {
            $query->where('status', $status);
        } else {
            $query->whereIn('status', ['payout_pending', 'withdrawal_queued', 'withdrawn']);
        }

        return response()->json($query->paginate(25));
    }

    public function manualSettleEarnWithdrawal(Request $request, LendingPosition $position): JsonResponse
    {
        $validated = $request->validate([
            'tx_hash' => ['required', 'string', 'size:66'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        return response()->json([
            'position' => $this->earn->manualSettleWithdrawal($position, $validated['tx_hash'], $staff, $validated['reason'], $request),
        ]);
    }

    public function disbursements(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('disbursement_status', ''));
        $query = Loan::query()->with(['user:id,phone'])->orderByDesc('id');
        if ($status !== '') {
            $query->where('disbursement_status', $status);
        } else {
            $query->whereIn('disbursement_status', ['awaiting_manual_disbursement', 'paid']);
        }

        return response()->json($query->paginate(25));
    }

    public function confirmDisbursement(Request $request, Loan $loan): JsonResponse
    {
        $validated = $request->validate([
            'disbursement_reference' => ['required', 'string', 'min:3', 'max:128'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        return response()->json([
            'loan' => $this->loans->confirmLoanDisbursement($loan, $validated['disbursement_reference'], $staff, $validated['reason'], $request),
        ]);
    }

    public function collateralReleases(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $query = CollateralPosition::query()->with(['loan', 'user:id,phone'])->orderByDesc('id');
        if ($status !== '') {
            $query->where('status', $status);
        } else {
            $query->whereIn('status', ['payout_pending', 'released']);
        }

        return response()->json($query->paginate(25));
    }

    public function manualSettleCollateralRelease(Request $request, CollateralPosition $position): JsonResponse
    {
        $validated = $request->validate([
            'tx_hash' => ['required', 'string', 'size:66'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        return response()->json([
            'collateral_position' => $this->loans->manualSettleCollateralRelease($position, $validated['tx_hash'], $staff, $validated['reason'], $request),
        ]);
    }
}
