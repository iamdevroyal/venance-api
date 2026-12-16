<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\P2P;

use App\Domains\PaymentVerification\Contracts\BankAccountResolverInterface;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\PaymentVerification\Services\KycNameMatcher;
use App\Domains\PaymentVerification\Services\PayoutAccountService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PayoutAccountController extends Controller
{
    public function __construct(
        private readonly PayoutAccountService $service,
    ) {
    }

    public function banks(BankAccountResolverInterface $resolver): JsonResponse
    {
        return response()->json($resolver->listNigerianBanks());
    }

    public function resolve(
        Request $request,
        BankAccountResolverInterface $resolver,
        KycNameMatcher $nameMatcher,
    ): JsonResponse {
        $validated = $request->validate([
            'bank_code' => ['required', 'string', 'max:16'],
            'account_number' => ['required', 'digits:10'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $preview = $resolver->resolveAccountPreview($validated['bank_code'], $validated['account_number']);

        $kycNameMatched = null;
        $matchScore = null;
        if ($preview['resolved'] && $preview['account_name'] !== null && $user->profile !== null) {
            $match = $nameMatcher->evaluate($user->profile, $preview['account_name']);
            $kycNameMatched = $match['matched'];
            $matchScore = $match['score'];
        }

        return response()->json([
            'resolved' => $preview['resolved'],
            'account_name' => $preview['account_name'],
            'bank_code' => trim($validated['bank_code']),
            'account_number' => trim($validated['account_number']),
            'kyc_name_matched' => $kycNameMatched,
            'kyc_name_match_score' => $matchScore,
            'source' => $preview['source'],
            'message' => $preview['message'],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $accounts = UserPayoutAccount::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get();

        return response()->json(['payout_accounts' => $accounts]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bank_code' => ['required', 'string', 'max:16'],
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'digits:10'],
            'account_name' => ['nullable', 'string', 'max:160'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        $account = $this->service->register(
            user: $user,
            bankCode: $validated['bank_code'],
            bankName: $validated['bank_name'],
            accountNumber: $validated['account_number'],
            declaredAccountName: $validated['account_name'] ?? null,
            request: $request,
        );

        return response()->json(['payout_account' => $account], Response::HTTP_CREATED);
    }
}
