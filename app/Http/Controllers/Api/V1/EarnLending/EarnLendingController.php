<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\EarnLending;

use App\Domains\EarnLending\Models\LendingPool;
use App\Domains\EarnLending\Models\LendingPosition;
use App\Domains\EarnLending\Models\Loan;
use App\Domains\EarnLending\Services\CollateralLoanService;
use App\Domains\EarnLending\Services\EarnPoolService;
use App\Domains\EarnLending\Services\LendingConfigService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EarnLendingController extends Controller
{
    public function __construct(
        private readonly LendingConfigService $config,
        private readonly EarnPoolService $earn,
        private readonly CollateralLoanService $loans,
    ) {
    }

    public function pools(): JsonResponse
    {
        $settings = $this->config->current();

        return response()->json([
            'earn_enabled' => $settings['earn_enabled'],
            'loans_enabled' => $settings['loans_enabled'],
            'min_kyc_tier' => $settings['min_kyc_tier'],
            'loan_terms' => [
                'initial_ltv_bps' => $settings['initial_ltv_bps'],
                'margin_call_ltv_bps' => $settings['margin_call_ltv_bps'],
                'liquidation_ltv_bps' => $settings['liquidation_ltv_bps'],
                'base_apr_bps' => $settings['base_apr_bps'],
                'origination_fee_bps' => $settings['origination_fee_bps'],
                'liquidation_penalty_bps' => $settings['liquidation_penalty_bps'],
                'cure_period_hours' => $settings['cure_period_hours'],
                'min_loan_ngn_kobo' => $settings['min_loan_ngn_kobo'],
                'max_loan_ngn_kobo' => $settings['max_loan_ngn_kobo'],
            ],
            'valuation' => $this->loans->getValuationSummary((int) $settings['stale_price_ttl_minutes']),
            'pools' => $this->earn->listPools(),
        ]);
    }

    public function positions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        return response()->json(
            LendingPosition::query()
                ->where('user_id', $user->id)
                ->with('pool')
                ->orderByDesc('id')
                ->paginate(25),
        );
    }

    public function supply(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pool_id' => ['required', 'integer', 'exists:lending_pools,id'],
            'amount_wei' => ['required', 'string', 'regex:/^\d+$/'],
            'accept_terms' => ['required', 'boolean'],
            'terms_version' => ['required', 'string', 'max:32'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $pool = LendingPool::query()->findOrFail($validated['pool_id']);

        $position = $this->earn->initiateSupply(
            user: $user,
            pool: $pool,
            amountWei: $validated['amount_wei'],
            acceptTerms: (bool) $validated['accept_terms'],
            termsVersion: $validated['terms_version'],
        );

        return response()->json(['position' => $position], 201);
    }

    public function confirmSupplyDepositHash(Request $request, LendingPosition $position): JsonResponse
    {
        $validated = $request->validate([
            'tx_hash' => ['required', 'string', 'size:66'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        return response()->json([
            'position' => $this->earn->confirmSupplyDepositHash($user, $position, $validated['tx_hash']),
        ]);
    }

    public function withdraw(Request $request, LendingPosition $position): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? 'earn_wd_'.uniqid('', true)));

        return response()->json([
            'position' => $this->earn->requestWithdrawal($user, $position, $key),
        ]);
    }

    public function loans(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        return response()->json(
            Loan::query()
                ->where('user_id', $user->id)
                ->with(['collateralPosition', 'repayments', 'liquidationEvents'])
                ->orderByDesc('id')
                ->paginate(25),
        );
    }

    public function showLoan(Request $request, Loan $loan): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');
        if ((int) $loan->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this loan.');
        }

        return response()->json([
            'loan' => $loan->load(['collateralPosition', 'repayments', 'liquidationEvents']),
        ]);
    }

    public function applyLoan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'collateral_very_wei' => ['required', 'string', 'regex:/^\d+$/'],
            'principal_ngn_kobo' => ['required', 'integer', 'min:100'],
            'payout_account_id' => ['required', 'integer'],
            'term_days' => ['sometimes', 'integer', 'min:7', 'max:365'],
            'accept_terms' => ['required', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        $loan = $this->loans->applyForLoan(
            user: $user,
            collateralVeryWei: $validated['collateral_very_wei'],
            principalNgnKobo: (int) $validated['principal_ngn_kobo'],
            payoutAccountId: (int) $validated['payout_account_id'],
            termDays: (int) ($validated['term_days'] ?? 30),
            acceptTerms: (bool) $validated['accept_terms'],
        );

        return response()->json(['loan' => $loan], 201);
    }

    public function submitCollateralDepositHash(Request $request, Loan $loan): JsonResponse
    {
        $validated = $request->validate([
            'tx_hash' => ['required', 'string', 'size:66'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        return response()->json([
            'loan' => $this->loans->submitCollateralDepositHash($user, $loan, $validated['tx_hash']),
        ]);
    }

    public function initializeRepayment(Request $request, Loan $loan): JsonResponse
    {
        $validated = $request->validate([
            'amount_ngn_kobo' => ['required', 'integer', 'min:100'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        return response()->json([
            'payment' => $this->loans->initializeRepayment($user, $loan, (int) $validated['amount_ngn_kobo']),
        ]);
    }

    public function repayLoan(Request $request, Loan $loan): JsonResponse
    {
        $validated = $request->validate([
            'amount_ngn_kobo' => ['required', 'integer', 'min:100'],
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
            'payment_reference' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? ''));

        $repayment = $this->loans->repayLoan(
            user: $user,
            loan: $loan,
            amountNgnKobo: (int) $validated['amount_ngn_kobo'],
            idempotencyKey: $key,
            paymentReference: $validated['payment_reference'] ?? null,
        );

        return response()->json(['repayment' => $repayment]);
    }
}
