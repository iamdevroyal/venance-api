<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Services;

use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\PaymentVerification\Contracts\BankAccountResolverInterface;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PayoutAccountService
{
    public function __construct(
        private readonly BankAccountResolverInterface $bankResolver,
        private readonly KycNameMatcher $nameMatcher,
        private readonly AdminAuditService $audit,
    ) {
    }

    public function register(
        User $user,
        string $bankCode,
        string $bankName,
        string $accountNumber,
        ?string $declaredAccountName = null,
        ?Request $request = null,
    ): UserPayoutAccount {
        $profile = $user->profile;
        if ($profile === null) {
            throw ValidationException::withMessages([
                'account_name' => ['Complete your KYC profile name before adding a Nigerian payout bank account.'],
            ]);
        }

        // Resolve authoritative bank account name via server-side bank enquiry.
        $verifiedAccountName = $this->bankResolver->resolveAccountName($bankCode, $accountNumber, $declaredAccountName);

        $match = $this->nameMatcher->evaluate($profile, $verifiedAccountName);
        if (! $match['matched']) {
            throw ValidationException::withMessages([
                'account_name' => ['Bank account holder name must match your verified KYC legal name (third-party accounts are not permitted).'],
            ]);
        }

        $method = PaymentMethod::query()
            ->where('code', 'ngn_bank_transfer')
            ->where('is_active', true)
            ->firstOrFail();

        $account = UserPayoutAccount::query()->create([
            'user_id' => $user->id,
            'payment_method_id' => $method->id,
            'bank_code' => trim($bankCode),
            'bank_name' => trim($bankName),
            'account_number' => trim($accountNumber),
            'account_name' => $verifiedAccountName,
            'kyc_name_match_score' => $match['score'],
            'kyc_name_matched' => true,
            'is_verified' => true,
            'is_active' => true,
        ]);

        $this->audit->record(
            actorType: User::class,
            actorId: (int) $user->id,
            action: 'payout_account.registered',
            targetType: UserPayoutAccount::class,
            targetId: $account->id,
            afterState: [
                'bank_code' => $account->bank_code,
                'account_tail' => substr($account->account_number, -4),
                'kyc_name_match_score' => $account->kyc_name_match_score,
            ],
            request: $request,
        );

        return $account;
    }
}
