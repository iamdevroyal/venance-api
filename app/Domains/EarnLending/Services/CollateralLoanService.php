<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\EarnLending\Models\CollateralPosition;
use App\Domains\EarnLending\Models\LendingPosition;
use App\Domains\EarnLending\Models\LiquidationEvent;
use App\Domains\EarnLending\Models\Loan;
use App\Domains\EarnLending\Models\LoanRepayment;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\MarketData\Services\MarketDataService;
use App\Domains\MarketData\Services\PriceOracleService;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\PaymentVerification\Contracts\PaymentGatewayInterface;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\Store\Models\StoreOrder;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CollateralLoanService
{
    private const string WEI_PER_VERY = '1000000000000000000';

    public function __construct(
        private readonly LendingConfigService $config,
        private readonly BlockchainGatewayInterface $gateway,
        private readonly MarketDataService $marketData,
        private readonly LedgerService $ledger,
        private readonly AdminAuditService $audit,
        private readonly PaymentGatewayInterface $paymentGateway,
        private readonly PriceOracleService $oracle,
    ) {
    }

    public function applyForLoan(
        User $user,
        string $collateralVeryWei,
        int $principalNgnKobo,
        int $payoutAccountId,
        int $termDays,
        bool $acceptTerms,
    ): Loan {
        $settings = $this->assertLoansOperational($user);
        $this->config->assertSegregatedCustody();

        if (! $acceptTerms) {
            throw ValidationException::withMessages(['accept_terms' => ['Explicit acceptance of loan and liquidation risk terms is required.']]);
        }

        if ($termDays < 7 || $termDays > 365) {
            throw ValidationException::withMessages(['term_days' => ['Loan term must be between 7 and 365 days.']]);
        }

        if ($principalNgnKobo < (int) $settings['min_loan_ngn_kobo'] || $principalNgnKobo > (int) $settings['max_loan_ngn_kobo']) {
            throw ValidationException::withMessages([
                'principal_ngn_kobo' => ["Loan principal must be between {$settings['min_loan_ngn_kobo']} and {$settings['max_loan_ngn_kobo']} kobo."],
            ]);
        }

        $activeWallet = $user->activeWallet;
        if ($activeWallet === null) {
            throw ValidationException::withMessages([
                'wallet' => ['You must bind an active read-only VeryChain wallet before posting collateral.'],
            ]);
        }

        $payout = UserPayoutAccount::query()
            ->whereKey($payoutAccountId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ($payout === null || ! $payout->is_verified || ! $payout->kyc_name_matched) {
            throw ValidationException::withMessages([
                'payout_account_id' => ['Loan disbursement requires an active, verified, KYC name-matched NGN payout account.'],
            ]);
        }

        $baseWei = trim($collateralVeryWei);
        if (! preg_match('/^\d+$/', $baseWei) || bccomp($baseWei, self::WEI_PER_VERY, 0) < 0) {
            throw ValidationException::withMessages(['collateral_very_wei' => ['Collateral must be at least 1 VERY (10^18 wei).']]);
        }

        // Strict non-stale market valuation gate (PRD 15.2).
        $rate = $this->resolveFreshMarketRateOrFail((int) $settings['stale_price_ttl_minutes']);

        $collateralValueKobo = bcdiv(bcmul($baseWei, (string) $rate, 0), self::WEI_PER_VERY, 0);
        if (bccomp($collateralValueKobo, '0', 0) <= 0) {
            throw ValidationException::withMessages(['collateral_very_wei' => ['Collateral NGN valuation must be positive.']]);
        }

        $initialLtvBps = (int) $settings['initial_ltv_bps'];
        $maxBorrowKobo = bcdiv(bcmul($collateralValueKobo, (string) $initialLtvBps, 0), '10000', 0);

        if (bccomp((string) $principalNgnKobo, $maxBorrowKobo, 0) > 0) {
            throw ValidationException::withMessages([
                'principal_ngn_kobo' => ["Requested loan exceeds maximum initial LTV ({$initialLtvBps} bps -> {$maxBorrowKobo} kobo max against posted collateral)."],
            ]);
        }

        $currentLtvBps = (int) bcdiv(bcmul((string) $principalNgnKobo, '10000', 0), $collateralValueKobo, 0);
        $vaultAddress = strtolower((string) $settings['custody_segregation']['collateral_vault_address']);
        [$suffix, $expectedDepositWei] = $this->allocateUniqueVeryAmount($baseWei);

        return DB::transaction(function () use (
            $user,
            $payout,
            $principalNgnKobo,
            $settings,
            $termDays,
            $initialLtvBps,
            $currentLtvBps,
            $rate,
            $vaultAddress,
            $activeWallet,
            $baseWei,
            $suffix,
            $expectedDepositWei,
        ): Loan {
            $this->assertSufficientLendingCapital($principalNgnKobo);

            $loan = Loan::query()->create([
                'reference' => 'LON-'.strtoupper(Str::random(10)),
                'user_id' => $user->id,
                'payout_account_id' => $payout->id,
                'loan_currency' => 'NGN',
                'principal_ngn_kobo' => $principalNgnKobo,
                'fee_ngn_kobo' => 0,
                'interest_accrued_ngn_kobo' => 0,
                'repaid_ngn_kobo' => 0,
                'interest_apr_bps' => (int) $settings['base_apr_bps'],
                'term_days' => $termDays,
                'initial_ltv_bps' => $initialLtvBps,
                'margin_call_ltv_bps' => (int) $settings['margin_call_ltv_bps'],
                'liquidation_ltv_bps' => (int) $settings['liquidation_ltv_bps'],
                'current_ltv_bps' => $currentLtvBps,
                'valuation_rate_kobo_per_very' => $rate,
                'last_valuated_at' => now(),
                'status' => 'awaiting_collateral',
                'terms_version' => '2026.12.1',
                'consent_accepted_at' => now(),
            ]);

            CollateralPosition::query()->create([
                'reference' => 'COL-'.strtoupper(Str::random(10)),
                'loan_id' => $loan->id,
                'user_id' => $user->id,
                'vault_address' => $vaultAddress,
                'sender_linked_address' => strtolower($activeWallet->address),
                'base_very_amount_wei' => $baseWei,
                'unique_suffix_wei' => $suffix,
                'expected_deposit_wei' => $expectedDepositWei,
                'open_expected_deposit_lock' => $expectedDepositWei,
                'status' => 'awaiting_deposit',
                'deposit_deadline_at' => now()->addMinutes(30),
            ]);

            return $loan->load(['collateralPosition', 'payoutAccount']);
        });
    }

    public function submitCollateralDepositHash(User $user, Loan $loan, string $rawTxHash): Loan
    {
        if ((int) $loan->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this loan.');
        }

        $settings = $this->assertLoansOperational($user);
        $this->config->assertSegregatedCustody();

        $txHash = strtolower(trim($rawTxHash));
        if (! preg_match('/^0x[0-9a-f]{64}$/', $txHash)) {
            throw ValidationException::withMessages(['tx_hash' => ['Provide a valid 66-character VeryChain transaction hash (0x...).']]);
        }

        $collateral = CollateralPosition::query()->where('loan_id', $loan->id)->firstOrFail();

        if ($this->isTxHashUsedElsewhere($txHash, 'collateral_position', $collateral->id)) {
            RiskAlert::query()->create([
                'user_id' => $user->id,
                'alert_type' => 'duplicate_tx_hash_attempt',
                'severity' => 'high',
                'status' => 'open',
                'details' => ['tx_hash' => $txHash, 'loan_id' => $loan->id],
            ]);

            throw ValidationException::withMessages(['tx_hash' => ['This transaction hash is already allocated to another deposit.']]);
        }

        if ($loan->status !== 'awaiting_collateral' || $collateral->status !== 'awaiting_deposit') {
            if (in_array($loan->status, ['active', 'margin_call', 'liquidating', 'repaid', 'liquidated'], true)) {
                return $loan->load(['collateralPosition', 'repayments']);
            }

            throw ValidationException::withMessages(['loan' => ["Loan status {$loan->status} cannot accept collateral."]]);
        }

        if ($collateral->deposit_deadline_at->isPast()) {
            throw ValidationException::withMessages(['loan' => ['Collateral deposit deadline has expired.']]);
        }

        $chainTx = $this->gateway->getTransactionDetails($txHash);
        if ($chainTx === null) {
            throw ValidationException::withMessages(['tx_hash' => ['Transaction not yet found on VeryChain RPC.']]);
        }

        $requiredChainId = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613));
        if ($chainTx->chainId !== $requiredChainId || $chainTx->receiptSucceeded !== true) {
            throw ValidationException::withMessages(['tx_hash' => ['Transaction failed or does not match VeryChain Chain ID 4613.']]);
        }

        if (strtolower((string) ($chainTx->toAddress ?? '')) !== strtolower($collateral->vault_address)) {
            throw ValidationException::withMessages([
                'tx_hash' => ['Collateral must be sent strictly to the segregated COLLATERAL_VAULT_ADDRESS (never P2P escrow).'],
            ]);
        }

        if (strtolower($chainTx->fromAddress) !== strtolower($collateral->sender_linked_address)) {
            RiskAlert::query()->create([
                'user_id' => $user->id,
                'alert_type' => 'collateral_wrong_sender_deposit',
                'severity' => 'high',
                'status' => 'open',
                'details' => ['loan_id' => $loan->id, 'tx_hash' => $txHash],
            ]);

            throw ValidationException::withMessages(['tx_hash' => ['Deposit sender address does not match your linked VeryChain wallet.']]);
        }

        $expectedWei = $this->normalizeInt((string) $collateral->expected_deposit_wei);
        if (bccomp($chainTx->value->toWei(), $expectedWei, 0) !== 0) {
            throw ValidationException::withMessages(['tx_hash' => ["Deposit mismatch: expected exact {$expectedWei} wei."]]);
        }

        $requiredConfs = max(1, PlatformSettingsCatalog::int('verychain_confirmations_required', (int) config('verychain.confirmations_required', 12)));
        if ($chainTx->confirmations < $requiredConfs) {
            throw ValidationException::withMessages(['tx_hash' => ["Transaction needs {$requiredConfs} confirmations (currently {$chainTx->confirmations})."]]);
        }

        return DB::transaction(function () use ($loan, $collateral, $user, $txHash, $expectedWei, $settings): Loan {
            /** @var Loan $lockedLoan */
            $lockedLoan = Loan::query()->whereKey($loan->id)->lockForUpdate()->firstOrFail();
            /** @var CollateralPosition $lockedCol */
            $lockedCol = CollateralPosition::query()->whereKey($collateral->id)->lockForUpdate()->firstOrFail();

            if ($lockedLoan->status !== 'awaiting_collateral') {
                return $lockedLoan->load(['collateralPosition', 'repayments']);
            }

            $this->assertSufficientLendingCapital($lockedLoan->principal_ngn_kobo);

            $principal = (string) $lockedLoan->principal_ngn_kobo;
            $originationFeeBps = (int) $settings['origination_fee_bps'];
            $feeKobo = (int) bcdiv(bcmul($principal, (string) $originationFeeBps, 0), '10000', 0);
            $netDisbursementKobo = bcsub($principal, (string) $feeKobo, 0);

            $lines = [
                new LedgerPostingLine('collateral_vault_asset_very', EntryDirection::Debit, AssetCode::VERY, $expectedWei),
                new LedgerPostingLine('collateral_user_liability_very', EntryDirection::Credit, AssetCode::VERY, $expectedWei),
                new LedgerPostingLine('loans_receivable_ngn', EntryDirection::Debit, AssetCode::NGN, $principal),
                new LedgerPostingLine('lending_capital_ngn', EntryDirection::Credit, AssetCode::NGN, $netDisbursementKobo),
            ];

            if ($feeKobo > 0) {
                $lines[] = new LedgerPostingLine('loans_fee_revenue_ngn', EntryDirection::Credit, AssetCode::NGN, (string) $feeKobo);
            }

            $journal = $this->ledger->postJournal(
                idempotencyKey: "loan_activate:{$lockedLoan->id}:{$txHash}",
                description: "Collateral lock & NGN loan disbursement for {$lockedLoan->reference}",
                lines: $lines,
                referenceType: Loan::class,
                referenceId: (string) $lockedLoan->id,
                postedByType: User::class,
                postedById: (int) $user->id,
            );

            $now = now();
            $lockedCol->deposit_tx_hash = $txHash;
            $lockedCol->open_expected_deposit_lock = null;
            $lockedCol->locked_very_wei = $expectedWei;
            $lockedCol->status = 'locked';
            $lockedCol->locked_at = $now;
            $lockedCol->collateral_journal_id = $journal->id;
            $lockedCol->save();

            $lockedLoan->fee_ngn_kobo = $feeKobo;
            $lockedLoan->status = 'active';
            $lockedLoan->disbursement_status = 'awaiting_manual_disbursement';
            $lockedLoan->disbursed_at = $now;
            $lockedLoan->due_at = $now->copy()->addDays($lockedLoan->term_days);
            $lockedLoan->disbursement_journal_id = $journal->id;
            $lockedLoan->save();

            if (strtolower(PlatformSettingsCatalog::string('payment_gateway_driver', (string) config('venance.payment.gateway_driver', 'sandbox'))) === 'paystack') {
                /** @var UserPayoutAccount $payout */
                $payout = UserPayoutAccount::query()->findOrFail($lockedLoan->payout_account_id);
                try {
                    $transfer = $this->paymentGateway->sendNgnPayout(
                        bankCode: $payout->bank_code,
                        accountNumber: $payout->account_number,
                        accountName: $payout->account_name,
                        amountKobo: (int) $netDisbursementKobo,
                        reference: 'lon_'.strtolower($lockedLoan->reference),
                        reason: "Venance Collateral Loan {$lockedLoan->reference}",
                    );
                    $lockedLoan->disbursement_status = 'paid';
                    $lockedLoan->disbursement_reference = (string) ($transfer->transferCode ?: $transfer->reference);
                    $lockedLoan->save();
                } catch (\Throwable $e) {
                    RiskAlert::query()->create([
                        'user_id' => $lockedLoan->user_id,
                        'alert_type' => 'loan_paystack_disbursement_failed',
                        'severity' => 'high',
                        'status' => 'open',
                        'details' => [
                            'loan_id' => $lockedLoan->id,
                            'reference' => $lockedLoan->reference,
                            'error' => $e->getMessage(),
                        ],
                    ]);
                }
            }

            return $lockedLoan->load(['collateralPosition', 'repayments']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function initializeRepayment(User $user, Loan $loan, int $amountNgnKobo): array
    {
        if ((int) $loan->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this loan.');
        }

        $this->assertLoansOperational($user);

        if (! in_array($loan->status, ['active', 'margin_call'], true) || $amountNgnKobo <= 0) {
            throw ValidationException::withMessages([
                'loan' => ['Loan is not eligible for repayment or amount is non-positive.'],
            ]);
        }

        $reference = 'PSK-REP-'.$loan->id.'-'.strtoupper(Str::random(6));
        $email = $user->recovery_email ?: "customer-{$user->id}@venance.ng";

        $init = $this->paymentGateway->initializeTransaction(
            email: $email,
            amountKobo: $amountNgnKobo,
            reference: $reference,
            metadata: [
                'domain' => 'loan_repayment',
                'loan_id' => $loan->id,
                'user_id' => $user->id,
            ],
        );

        return [
            'reference' => $init->reference,
            'authorization_url' => $init->authorizationUrl,
            'access_code' => $init->accessCode,
            'amount_kobo' => $amountNgnKobo,
            'provider' => $init->provider,
        ];
    }

    public function repayLoan(
        User $user,
        Loan $loan,
        int $amountNgnKobo,
        string $idempotencyKey,
        ?string $paymentReference = null,
    ): LoanRepayment {
        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '') {
            throw ValidationException::withMessages(['idempotency_key' => ['Idempotency key is required for loan repayment.']]);
        }

        $existing = LoanRepayment::query()
            ->where('idempotency_key', $trimmedKey)
            ->with('loan.collateralPosition')
            ->first();

        if ($existing !== null) {
            if ((int) $existing->user_id !== (int) $user->id) {
                throw new HttpException(403, 'Idempotency key belongs to another borrower.');
            }

            return $existing;
        }

        if ((int) $loan->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this loan.');
        }

        $this->assertLoansOperational($user);

        if ($amountNgnKobo <= 0) {
            throw ValidationException::withMessages(['amount_ngn_kobo' => ['Repayment amount must be positive.']]);
        }

        $driver = strtolower(PlatformSettingsCatalog::string('payment_gateway_driver', (string) config('venance.payment.gateway_driver', 'sandbox')));
        $verifiedRef = $paymentReference;
        if ($driver === 'paystack') {
            if ($verifiedRef === null || trim($verifiedRef) === '') {
                throw ValidationException::withMessages([
                    'payment_reference' => ['A verified Paystack payment reference is required for NGN loan repayment.'],
                ]);
            }

            $verified = $this->paymentGateway->verifyTransaction($verifiedRef);
            if (! $verified->verified || $verified->currency !== 'NGN' || $verified->amountKobo !== $amountNgnKobo) {
                throw ValidationException::withMessages([
                    'payment_reference' => ['Paystack repayment verification failed or amount mismatch.'],
                ]);
            }
            $verifiedRef = $verified->reference;
        }

        return DB::transaction(function () use ($loan, $user, $amountNgnKobo, $trimmedKey, $verifiedRef): LoanRepayment {
            $existingLocked = LoanRepayment::query()->where('idempotency_key', $trimmedKey)->first();
            if ($existingLocked !== null) {
                return $existingLocked->load('loan.collateralPosition');
            }

            /** @var Loan $lockedLoan */
            $lockedLoan = Loan::query()->whereKey($loan->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedLoan->status, ['active', 'margin_call'], true)) {
                throw ValidationException::withMessages(['loan' => ["Loan in status {$lockedLoan->status} cannot accept normal repayments."]]);
            }

            /** @var CollateralPosition $lockedCol */
            $lockedCol = CollateralPosition::query()->where('loan_id', $lockedLoan->id)->lockForUpdate()->firstOrFail();

            $accruedInterest = $this->calculateCurrentInterest($lockedLoan);
            $lockedLoan->interest_accrued_ngn_kobo = $accruedInterest;

            $alreadyRepaid = (int) $lockedLoan->repaid_ngn_kobo;
            $priorInterestPaid = (int) LoanRepayment::query()->where('loan_id', $lockedLoan->id)->sum('interest_component_kobo');
            $priorPrincipalPaid = (int) LoanRepayment::query()->where('loan_id', $lockedLoan->id)->sum('principal_component_kobo');

            $remainingInterest = max(0, $accruedInterest - $priorInterestPaid);
            $remainingPrincipal = max(0, (int) $lockedLoan->principal_ngn_kobo - $priorPrincipalPaid);
            $totalOwed = $remainingInterest + $remainingPrincipal;

            if ($amountNgnKobo > $totalOwed) {
                throw ValidationException::withMessages([
                    'amount_ngn_kobo' => ["Repayment ({$amountNgnKobo}) exceeds total remaining owed ({$totalOwed} kobo)."],
                ]);
            }

            $interestComponent = min($amountNgnKobo, $remainingInterest);
            $principalComponent = $amountNgnKobo - $interestComponent;

            $lines = [
                new LedgerPostingLine('lending_capital_ngn', EntryDirection::Debit, AssetCode::NGN, (string) $amountNgnKobo),
            ];
            if ($principalComponent > 0) {
                $lines[] = new LedgerPostingLine('loans_receivable_ngn', EntryDirection::Credit, AssetCode::NGN, (string) $principalComponent);
            }
            if ($interestComponent > 0) {
                $lines[] = new LedgerPostingLine('loans_interest_revenue_ngn', EntryDirection::Credit, AssetCode::NGN, (string) $interestComponent);
            }

            $isFullSettlement = ($alreadyRepaid + $amountNgnKobo) >= ((int) $lockedLoan->principal_ngn_kobo + $accruedInterest);
            if ($isFullSettlement) {
                $lockedWei = $this->normalizeInt((string) $lockedCol->locked_very_wei);
                if (bccomp($lockedWei, '0', 0) > 0) {
                    $lines[] = new LedgerPostingLine('collateral_user_liability_very', EntryDirection::Debit, AssetCode::VERY, $lockedWei);
                    $lines[] = new LedgerPostingLine('collateral_vault_asset_very', EntryDirection::Credit, AssetCode::VERY, $lockedWei);
                }
            }

            $journal = $this->ledger->postJournal(
                idempotencyKey: "loan_repay:{$lockedLoan->id}:{$trimmedKey}",
                description: "NGN loan repayment for {$lockedLoan->reference}",
                lines: $lines,
                referenceType: Loan::class,
                referenceId: (string) $lockedLoan->id,
                postedByType: User::class,
                postedById: (int) $user->id,
            );

            $lockedLoan->repaid_ngn_kobo = $alreadyRepaid + $amountNgnKobo;
            if ($isFullSettlement) {
                $lockedLoan->status = 'repaid';
                $lockedLoan->repaid_at = now();
                $lockedLoan->cure_deadline_at = null;
                $lockedLoan->current_ltv_bps = 0;

                $lockedCol->released_very_wei = $lockedCol->locked_very_wei;
                $lockedCol->locked_very_wei = '0';
                $lockedCol->status = 'payout_pending';
                $lockedCol->released_at = null;
                $lockedCol->save();
            } else {
                $lockedWei = $this->normalizeInt((string) $lockedCol->locked_very_wei);
                $valKobo = bcdiv(bcmul($lockedWei, (string) $lockedLoan->valuation_rate_kobo_per_very, 0), self::WEI_PER_VERY, 0);
                $newRemainingPrincipal = max(0, $remainingPrincipal - $principalComponent);
                $newLtv = bccomp($valKobo, '0', 0) > 0
                    ? (int) bcdiv(bcmul((string) $newRemainingPrincipal, '10000', 0), $valKobo, 0)
                    : $lockedLoan->current_ltv_bps;

                $lockedLoan->current_ltv_bps = $newLtv;
                if ($lockedLoan->status === 'margin_call' && $newLtv < $lockedLoan->margin_call_ltv_bps) {
                    $lockedLoan->status = 'active';
                    $lockedLoan->cure_deadline_at = null;
                }
            }

            $lockedLoan->save();

            return LoanRepayment::query()->create([
                'reference' => 'REP-'.strtoupper(Str::random(10)),
                'loan_id' => $lockedLoan->id,
                'user_id' => $user->id,
                'idempotency_key' => $trimmedKey,
                'amount_ngn_kobo' => $amountNgnKobo,
                'principal_component_kobo' => $principalComponent,
                'interest_component_kobo' => $interestComponent,
                'payment_reference' => $verifiedRef ?: 'LON-REP-'.strtoupper(Str::random(8)),
                'ledger_journal_id' => $journal->id,
                'paid_at' => now(),
            ])->load('loan.collateralPosition');
        });
    }

    /**
     * @return array<string, int>
     */
    public function evaluateCollateralHealth(): array
    {
        $settings = $this->config->current();
        $staleMinutes = (int) $settings['stale_price_ttl_minutes'];

        try {
            $rate = $this->resolveFreshMarketRateOrFail($staleMinutes);
        } catch (ValidationException) {
            RiskAlert::query()->firstOrCreate(
                ['alert_type' => 'lending_stale_price_feed', 'status' => 'open'],
                ['severity' => 'medium', 'details' => ['reason' => 'Market median price stale or thin during collateral health check.']],
            );

            return ['evaluated' => 0, 'margin_calls' => 0, 'liquidations_triggered' => 0];
        }

        $loanIds = Loan::query()
            ->whereIn('status', ['active', 'margin_call'])
            ->pluck('id');

        $marginCalls = 0;
        $liquidationsTriggered = 0;

        foreach ($loanIds as $loanId) {
            DB::transaction(function () use ($loanId, $rate, $settings, &$marginCalls, &$liquidationsTriggered): void {
                /** @var Loan|null $loan */
                $loan = Loan::query()->whereKey($loanId)->lockForUpdate()->first();
                if ($loan === null || ! in_array($loan->status, ['active', 'margin_call'], true)) {
                    return;
                }

                /** @var CollateralPosition $col */
                $col = CollateralPosition::query()->where('loan_id', $loan->id)->lockForUpdate()->firstOrFail();

                $priorPrincipalPaid = (int) LoanRepayment::query()->where('loan_id', $loan->id)->sum('principal_component_kobo');
                $priorInterestPaid = (int) LoanRepayment::query()->where('loan_id', $loan->id)->sum('interest_component_kobo');
                $accruedInterest = $this->calculateCurrentInterest($loan);
                $loan->interest_accrued_ngn_kobo = $accruedInterest;

                $outstandingDebt = max(0, ((int) $loan->principal_ngn_kobo + $accruedInterest) - ($priorPrincipalPaid + $priorInterestPaid));
                $lockedWei = $this->normalizeInt((string) $col->locked_very_wei);
                $collateralValKobo = bcdiv(bcmul($lockedWei, (string) $rate, 0), self::WEI_PER_VERY, 0);

                $currentLtvBps = bccomp($collateralValKobo, '0', 0) > 0
                    ? (int) bcdiv(bcmul((string) $outstandingDebt, '10000', 0), $collateralValKobo, 0)
                    : 10000;

                $loan->current_ltv_bps = $currentLtvBps;
                $loan->valuation_rate_kobo_per_very = $rate;
                $loan->last_valuated_at = now();

                $cureExpired = $loan->status === 'margin_call' && $loan->cure_deadline_at !== null && $loan->cure_deadline_at->isPast();

                if ($currentLtvBps >= $loan->liquidation_ltv_bps || $cureExpired) {
                    $loan->status = 'liquidating';
                    $loan->save();

                    LiquidationEvent::query()->create([
                        'reference' => 'LIQ-'.strtoupper(Str::random(10)),
                        'loan_id' => $loan->id,
                        'collateral_position_id' => $col->id,
                        'status' => 'pending_approval',
                        'liquidation_type' => 'full',
                        'ltv_bps_at_trigger' => $currentLtvBps,
                        'valuation_rate_kobo_per_very' => $rate,
                        'reason' => $cureExpired
                            ? 'Margin call cure period expired.'
                            : "LTV ({$currentLtvBps} bps) breached liquidation threshold ({$loan->liquidation_ltv_bps} bps).",
                    ]);

                    RiskAlert::query()->create([
                        'user_id' => $loan->user_id,
                        'alert_type' => 'loan_liquidation_triggered',
                        'severity' => 'critical',
                        'status' => 'open',
                        'details' => ['loan_id' => $loan->id, 'ltv_bps' => $currentLtvBps, 'rate_kobo' => $rate],
                    ]);

                    $liquidationsTriggered++;
                } elseif ($currentLtvBps >= $loan->margin_call_ltv_bps && $loan->status === 'active') {
                    $loan->status = 'margin_call';
                    $loan->cure_deadline_at = now()->addHours((int) $settings['cure_period_hours']);
                    $loan->save();

                    RiskAlert::query()->create([
                        'user_id' => $loan->user_id,
                        'alert_type' => 'loan_margin_call',
                        'severity' => 'high',
                        'status' => 'open',
                        'details' => ['loan_id' => $loan->id, 'ltv_bps' => $currentLtvBps, 'cure_deadline' => $loan->cure_deadline_at->toIso8601String()],
                    ]);

                    $marginCalls++;
                } else {
                    $loan->save();
                }
            });
        }

        return [
            'evaluated' => $loanIds->count(),
            'margin_calls' => $marginCalls,
            'liquidations_triggered' => $liquidationsTriggered,
        ];
    }

    public function approveAndExecuteLiquidation(
        LiquidationEvent $event,
        StaffUser $staff,
        string $reason,
        string $idempotencyKey,
        ?Request $request = null,
    ): LiquidationEvent {
        $settings = $this->config->current();

        return DB::transaction(function () use ($event, $staff, $reason, $idempotencyKey, $request, $settings): LiquidationEvent {
            /** @var LiquidationEvent $lockedEvent */
            $lockedEvent = LiquidationEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($lockedEvent->status === 'executed') {
                return $lockedEvent->load(['loan', 'collateralPosition']);
            }

            if ($lockedEvent->status !== 'pending_approval') {
                throw ValidationException::withMessages(['liquidation' => ["Liquidation in status {$lockedEvent->status} cannot execute."]]);
            }

            /** @var Loan $lockedLoan */
            $lockedLoan = Loan::query()->whereKey($lockedEvent->loan_id)->lockForUpdate()->firstOrFail();
            /** @var CollateralPosition $lockedCol */
            $lockedCol = CollateralPosition::query()->whereKey($lockedEvent->collateral_position_id)->lockForUpdate()->firstOrFail();

            $priorPrincipalPaid = (int) LoanRepayment::query()->where('loan_id', $lockedLoan->id)->sum('principal_component_kobo');
            $priorInterestPaid = (int) LoanRepayment::query()->where('loan_id', $lockedLoan->id)->sum('interest_component_kobo');
            $remainingPrincipal = max(0, (int) $lockedLoan->principal_ngn_kobo - $priorPrincipalPaid);
            $remainingInterest = max(0, (int) $lockedLoan->interest_accrued_ngn_kobo - $priorInterestPaid);
            $outstandingDebt = $remainingPrincipal + $remainingInterest;

            $penaltyBps = (int) $settings['liquidation_penalty_bps'];
            $penaltyTarget = (int) bcdiv(bcmul((string) $outstandingDebt, (string) $penaltyBps, 0), '10000', 0);
            $totalTargetKobo = $outstandingDebt + $penaltyTarget;

            $rate = max(1, (int) $lockedEvent->valuation_rate_kobo_per_very);
            $lockedWei = $this->normalizeInt((string) $lockedCol->locked_very_wei);
            $neededWei = bcdiv(bcmul((string) $totalTargetKobo, self::WEI_PER_VERY, 0), (string) $rate, 0);

            $liquidatedWei = bccomp($neededWei, $lockedWei, 0) >= 0 ? $lockedWei : $neededWei;
            $surplusWei = bcsub($lockedWei, $liquidatedWei, 0);
            $grossProceedsKobo = (int) bcdiv(bcmul($liquidatedWei, (string) $rate, 0), self::WEI_PER_VERY, 0);

            $principalSettled = min($remainingPrincipal, $grossProceedsKobo);
            $interestSettled = min($remainingInterest, max(0, $grossProceedsKobo - $principalSettled));
            $penaltySettled = min($penaltyTarget, max(0, $grossProceedsKobo - $principalSettled - $interestSettled));
            $totalSettledNgn = $principalSettled + $interestSettled + $penaltySettled;

            $lines = [
                new LedgerPostingLine('collateral_user_liability_very', EntryDirection::Debit, AssetCode::VERY, $lockedWei),
                new LedgerPostingLine('collateral_vault_asset_very', EntryDirection::Credit, AssetCode::VERY, $lockedWei),
            ];

            if ($totalSettledNgn > 0) {
                $lines[] = new LedgerPostingLine('liquidation_clearing_ngn', EntryDirection::Debit, AssetCode::NGN, (string) $totalSettledNgn);
                if ($principalSettled > 0) {
                    $lines[] = new LedgerPostingLine('loans_receivable_ngn', EntryDirection::Credit, AssetCode::NGN, (string) $principalSettled);
                }
                if ($interestSettled > 0) {
                    $lines[] = new LedgerPostingLine('loans_interest_revenue_ngn', EntryDirection::Credit, AssetCode::NGN, (string) $interestSettled);
                }
                if ($penaltySettled > 0) {
                    $lines[] = new LedgerPostingLine('loans_fee_revenue_ngn', EntryDirection::Credit, AssetCode::NGN, (string) $penaltySettled);
                }
            }

            $journal = $this->ledger->postJournal(
                idempotencyKey: "loan_liquidation:{$lockedEvent->id}:{$idempotencyKey}",
                description: "Staff-approved collateral liquidation for {$lockedLoan->reference}: {$reason}",
                lines: $lines,
                referenceType: LiquidationEvent::class,
                referenceId: (string) $lockedEvent->id,
                postedByType: StaffUser::class,
                postedById: (int) $staff->id,
            );

            $lockedCol->liquidated_very_wei = $liquidatedWei;
            $lockedCol->released_very_wei = $surplusWei;
            $lockedCol->locked_very_wei = '0';
            $lockedCol->status = bccomp($surplusWei, '0', 0) > 0 ? 'payout_pending' : 'liquidated';
            $lockedCol->released_at = null;
            $lockedCol->save();

            $lockedLoan->repaid_ngn_kobo += ($principalSettled + $interestSettled);
            $lockedLoan->status = 'liquidated';
            $lockedLoan->save();

            $lockedEvent->approved_by_staff_id = $staff->id;
            $lockedEvent->status = 'executed';
            $lockedEvent->collateral_liquidated_wei = $liquidatedWei;
            $lockedEvent->gross_ngn_proceeds_kobo = $grossProceedsKobo;
            $lockedEvent->debt_settled_kobo = $principalSettled + $interestSettled;
            $lockedEvent->penalty_kobo = $penaltySettled;
            $lockedEvent->surplus_very_wei = $surplusWei;
            $lockedEvent->reason = $reason;
            $lockedEvent->ledger_journal_id = $journal->id;
            $lockedEvent->executed_at = now();
            $lockedEvent->save();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'loan.liquidated',
                targetType: LiquidationEvent::class,
                targetId: $lockedEvent->id,
                reason: $reason,
                beforeState: ['loan_status' => 'liquidating', 'locked_wei' => $lockedWei],
                afterState: ['loan_status' => 'liquidated', 'liquidated_wei' => $liquidatedWei, 'surplus_wei' => $surplusWei],
                request: $request,
            );

            return $lockedEvent->load(['loan', 'collateralPosition']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function adjustLendingCapital(
        string $operation,
        int $amountKobo,
        StaffUser $staff,
        string $reason,
        string $idempotencyKey,
        ?Request $request = null,
    ): array {
        if (! in_array($operation, ['deposit', 'withdraw'], true) || $amountKobo <= 0) {
            throw ValidationException::withMessages(['operation' => ['Specify deposit or withdraw with positive amount_kobo.']]);
        }

        return DB::transaction(function () use ($operation, $amountKobo, $staff, $reason, $idempotencyKey, $request): array {
            $capitalAccount = LedgerAccount::query()
                ->where('code', 'lending_capital_ngn')
                ->lockForUpdate()
                ->firstOrFail();

            $beforeBalance = $this->normalizeInt((string) $capitalAccount->balance_base_units);
            $amountStr = (string) $amountKobo;

            if ($operation === 'withdraw' && bccomp($beforeBalance, $amountStr, 0) < 0) {
                throw ValidationException::withMessages(['amount_kobo' => ['Insufficient lending capital balance for withdrawal.']]);
            }

            $lines = $operation === 'deposit'
                ? [
                    new LedgerPostingLine('lending_capital_ngn', EntryDirection::Debit, AssetCode::NGN, $amountStr),
                    new LedgerPostingLine('lending_funding_equity_ngn', EntryDirection::Credit, AssetCode::NGN, $amountStr),
                ]
                : [
                    new LedgerPostingLine('lending_funding_equity_ngn', EntryDirection::Debit, AssetCode::NGN, $amountStr),
                    new LedgerPostingLine('lending_capital_ngn', EntryDirection::Credit, AssetCode::NGN, $amountStr),
                ];

            $journal = $this->ledger->postJournal(
                idempotencyKey: "lending_capital:{$operation}:{$idempotencyKey}",
                description: "Lending NGN capital {$operation}: {$reason}",
                lines: $lines,
                referenceType: LedgerAccount::class,
                referenceId: (string) $capitalAccount->id,
                postedByType: StaffUser::class,
                postedById: (int) $staff->id,
            );

            $capitalAccount->refresh();
            $afterBalance = $this->normalizeInt((string) $capitalAccount->balance_base_units);

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: "lending.capital_{$operation}",
                targetType: LedgerAccount::class,
                targetId: $capitalAccount->code,
                reason: $reason,
                beforeState: ['balance_kobo' => $beforeBalance],
                afterState: ['balance_kobo' => $afterBalance, 'journal_id' => $journal->id],
                request: $request,
            );

            return [
                'account_code' => $capitalAccount->code,
                'balance_kobo' => $afterBalance,
                'journal_id' => $journal->id,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function reconcile(): array
    {
        $codes = [
            'earn_pool_asset_very',
            'earn_user_principal_liability',
            'earn_yield_reserve_very',
            'earn_user_yield_payable',
            'earn_fee_revenue_very',
            'collateral_vault_asset_very',
            'collateral_user_liability_very',
            'lending_capital_ngn',
            'loans_receivable_ngn',
            'loans_interest_revenue_ngn',
            'loans_fee_revenue_ngn',
        ];

        $accounts = LedgerAccount::query()->whereIn('code', $codes)->get()->keyBy('code');
        $bal = fn (string $c): string => $accounts->has($c)
            ? $this->normalizeInt((string) $accounts->get($c)->balance_base_units)
            : '0';

        $activeEarnPrincipal = LendingPosition::query()
            ->whereIn('status', ['active', 'withdrawal_queued'])
            ->pluck('principal_wei')
            ->reduce(fn (string $c, mixed $v): string => bcadd($c, $this->normalizeInt((string) $v), 0), '0');

        $lockedCollateral = CollateralPosition::query()
            ->where('status', 'locked')
            ->pluck('locked_very_wei')
            ->reduce(fn (string $c, mixed $v): string => bcadd($c, $this->normalizeInt((string) $v), 0), '0');

        $openLoanPrincipal = 0;
        $openLoans = Loan::query()->whereIn('status', ['active', 'margin_call', 'liquidating'])->get();
        foreach ($openLoans as $loan) {
            $paidPrincipal = (int) LoanRepayment::query()->where('loan_id', $loan->id)->sum('principal_component_kobo');
            $openLoanPrincipal += max(0, (int) $loan->principal_ngn_kobo - $paidPrincipal);
        }

        return [
            'reconciled' => bccomp($bal('earn_user_principal_liability'), $activeEarnPrincipal, 0) === 0
                && bccomp($bal('collateral_vault_asset_very'), $lockedCollateral, 0) === 0
                && bccomp($bal('collateral_user_liability_very'), $lockedCollateral, 0) === 0
                && bccomp($bal('loans_receivable_ngn'), (string) $openLoanPrincipal, 0) === 0,
            'balances' => [
                'earn_pool_asset_very_wei' => $bal('earn_pool_asset_very'),
                'earn_user_principal_liability_wei' => $bal('earn_user_principal_liability'),
                'earn_yield_reserve_very_wei' => $bal('earn_yield_reserve_very'),
                'earn_user_yield_payable_wei' => $bal('earn_user_yield_payable'),
                'earn_fee_revenue_very_wei' => $bal('earn_fee_revenue_very'),
                'collateral_vault_asset_very_wei' => $bal('collateral_vault_asset_very'),
                'collateral_user_liability_very_wei' => $bal('collateral_user_liability_very'),
                'lending_capital_ngn_kobo' => $bal('lending_capital_ngn'),
                'loans_receivable_ngn_kobo' => $bal('loans_receivable_ngn'),
                'loans_interest_revenue_ngn_kobo' => $bal('loans_interest_revenue_ngn'),
                'loans_fee_revenue_ngn_kobo' => $bal('loans_fee_revenue_ngn'),
            ],
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Cancel abandoned awaiting-deposit Earn & Collateral positions so unique deposit locks are freed.
     *
     * @return array<string, int>
     */
    public function expireUnfundedCollateralAndEarn(): array
    {
        $expiredEarnIds = LendingPosition::query()
            ->where('status', 'awaiting_deposit')
            ->where('deposit_deadline_at', '<=', now())
            ->pluck('id');

        $earnCancelled = 0;
        foreach ($expiredEarnIds as $id) {
            $done = DB::transaction(function () use ($id): bool {
                /** @var LendingPosition|null $locked */
                $locked = LendingPosition::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked === null || $locked->status !== 'awaiting_deposit' || ! $locked->deposit_deadline_at->isPast()) {
                    return false;
                }
                $locked->status = 'cancelled';
                $locked->open_expected_deposit_lock = null;
                $locked->save();

                return true;
            });
            if ($done) {
                $earnCancelled++;
            }
        }

        $expiredColIds = CollateralPosition::query()
            ->where('status', 'awaiting_deposit')
            ->where('deposit_deadline_at', '<=', now())
            ->pluck('id');

        $colCancelled = 0;
        foreach ($expiredColIds as $id) {
            $done = DB::transaction(function () use ($id): bool {
                /** @var CollateralPosition|null $col */
                $col = CollateralPosition::query()->whereKey($id)->lockForUpdate()->first();
                if ($col === null || $col->status !== 'awaiting_deposit' || ! $col->deposit_deadline_at->isPast()) {
                    return false;
                }
                /** @var Loan $loan */
                $loan = Loan::query()->whereKey($col->loan_id)->lockForUpdate()->firstOrFail();

                $col->status = 'cancelled';
                $col->open_expected_deposit_lock = null;
                $col->save();

                if ($loan->status === 'awaiting_collateral') {
                    $loan->status = 'cancelled';
                    $loan->save();
                }

                return true;
            });
            if ($done) {
                $colCancelled++;
            }
        }

        return [
            'earn_cancelled' => $earnCancelled,
            'collateral_cancelled' => $colCancelled,
        ];
    }

    /**
     * Live JSON-RPC reconciliation checking segregated Earn Pool & Collateral Vault balances.
     *
     * @return array<string, mixed>
     */
    public function reconcileOnchainCustody(): array
    {
        $dbReport = $this->reconcile();
        $cfg = $this->config->current()['custody_segregation'];
        $earnAddress = (string) $cfg['earn_pool_address'];
        $vaultAddress = (string) $cfg['collateral_vault_address'];

        $earnOnchainWei = $this->gateway->getNativeBalance($earnAddress)->balance->toWei();
        $vaultOnchainWei = $this->gateway->getNativeBalance($vaultAddress)->balance->toWei();

        $earnLedgerWei = (string) $dbReport['balances']['earn_pool_asset_very_wei'];
        $vaultLedgerWei = (string) $dbReport['balances']['collateral_vault_asset_very_wei'];

        $earnVariance = bcsub($earnOnchainWei, $earnLedgerWei, 0);
        $vaultVariance = bcsub($vaultOnchainWei, $vaultLedgerWei, 0);

        $custodyBalanced = bccomp($earnVariance, '0', 0) >= 0
            && bccomp($vaultVariance, '0', 0) >= 0
            && (bool) $dbReport['reconciled'];

        if (! $custodyBalanced) {
            RiskAlert::query()->create([
                'alert_type' => 'custody_reconciliation_mismatch',
                'severity' => 'critical',
                'status' => 'open',
                'details' => [
                    'earn_onchain_wei' => $earnOnchainWei,
                    'earn_ledger_wei' => $earnLedgerWei,
                    'vault_onchain_wei' => $vaultOnchainWei,
                    'vault_ledger_wei' => $vaultLedgerWei,
                ],
            ]);
        }

        return array_merge($dbReport, [
            'onchain_reconciled' => $custodyBalanced,
            'custody' => [
                'earn_pool_address' => $earnAddress,
                'earn_onchain_wei' => $earnOnchainWei,
                'earn_ledger_wei' => $earnLedgerWei,
                'earn_variance_wei' => $earnVariance,
                'collateral_vault_address' => $vaultAddress,
                'vault_onchain_wei' => $vaultOnchainWei,
                'vault_ledger_wei' => $vaultLedgerWei,
                'vault_variance_wei' => $vaultVariance,
            ],
        ]);
    }

    private function calculateCurrentInterest(Loan $loan): int
    {
        if ($loan->disbursed_at === null) {
            return 0;
        }

        $daysElapsed = max(1, (int) $loan->disbursed_at->diffInDays(now(), false));
        $annualInterest = bcdiv(bcmul((string) $loan->principal_ngn_kobo, (string) $loan->interest_apr_bps, 0), '10000', 0);

        return (int) bcdiv(bcmul($annualInterest, (string) $daysElapsed, 0), '365', 0);
    }

    public function confirmLoanDisbursement(
        Loan $loan,
        string $bankReference,
        StaffUser $staff,
        string $reason,
        ?Request $request = null,
    ): Loan {
        $cleanRef = trim($bankReference);
        if ($cleanRef === '') {
            throw ValidationException::withMessages(['disbursement_reference' => ['Provide the bank transfer reference.']]);
        }

        return DB::transaction(function () use ($loan, $cleanRef, $staff, $reason, $request): Loan {
            /** @var Loan $locked */
            $locked = Loan::query()->whereKey($loan->id)->lockForUpdate()->firstOrFail();
            if ($locked->disbursement_status === 'paid') {
                return $locked->load(['collateralPosition', 'repayments']);
            }
            if (! in_array($locked->status, ['active', 'margin_call'], true)) {
                throw ValidationException::withMessages(['loan' => ["Loan status {$locked->status} cannot confirm NGN disbursement."]]);
            }

            $beforeStatus = $locked->disbursement_status;
            $locked->disbursement_status = 'paid';
            $locked->disbursement_reference = $cleanRef;
            $locked->save();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'loan.disbursement_confirmed',
                targetType: Loan::class,
                targetId: $locked->id,
                reason: $reason,
                beforeState: ['disbursement_status' => $beforeStatus],
                afterState: ['disbursement_status' => 'paid', 'disbursement_reference' => $cleanRef],
                request: $request,
            );

            return $locked->load(['collateralPosition', 'repayments']);
        });
    }

    public function manualSettleCollateralRelease(
        CollateralPosition $position,
        string $rawTxHash,
        StaffUser $staff,
        string $reason,
        ?Request $request = null,
    ): CollateralPosition {
        $txHash = strtolower(trim($rawTxHash));
        if (! preg_match('/^0x[0-9a-f]{64}$/', $txHash)) {
            throw ValidationException::withMessages(['tx_hash' => ['Provide a valid 66-character VeryChain tx hash (0x...).']]);
        }

        if ($position->status === 'released' && $position->release_tx_hash === $txHash) {
            return $position;
        }
        if ($position->status !== 'payout_pending') {
            throw ValidationException::withMessages(['collateral' => ["Collateral status {$position->status} is not awaiting manual release settlement."]]);
        }
        if ($this->isTxHashUsedElsewhere($txHash, 'collateral_position', $position->id)) {
            throw ValidationException::withMessages(['tx_hash' => ['This transaction hash is already allocated elsewhere.']]);
        }

        $vaultAddress = $this->config->current()['custody_segregation']['collateral_vault_address'];
        $expectedWei = $this->normalizeInt((string) $position->released_very_wei);
        if (bccomp($expectedWei, '0', 0) <= 0) {
            throw ValidationException::withMessages(['collateral' => ['Pending collateral release amount is zero.']]);
        }

        $chainTx = $this->gateway->getTransactionDetails($txHash);
        if ($chainTx === null) {
            throw ValidationException::withMessages(['tx_hash' => ['Release transaction not yet found on VeryChain RPC.']]);
        }

        $requiredChainId = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('venance.verychain.chain_id', 4613));
        if ($chainTx->chainId !== $requiredChainId || ! $chainTx->receiptSucceeded) {
            throw ValidationException::withMessages(['tx_hash' => ['Release transaction failed or does not match VeryChain Chain ID 4613.']]);
        }
        if (strtolower($chainTx->fromAddress) !== strtolower($vaultAddress)) {
            throw ValidationException::withMessages(['tx_hash' => ['Release must originate from COLLATERAL_VAULT_ADDRESS.']]);
        }
        if (strtolower($chainTx->toAddress ?? '') !== strtolower($position->sender_linked_address)) {
            throw ValidationException::withMessages(['tx_hash' => ['Release destination does not match borrower linked wallet.']]);
        }
        if ($chainTx->value->toWei() !== $expectedWei) {
            throw ValidationException::withMessages(['tx_hash' => ["Release amount mismatch: expected exact {$expectedWei} wei."]]);
        }
        $requiredConfs = max(1, PlatformSettingsCatalog::int('verychain_confirmations_required', (int) config('venance.verychain.confirmations_required', 12)));
        if ($chainTx->confirmations < $requiredConfs) {
            throw ValidationException::withMessages(['tx_hash' => ["Transaction needs {$requiredConfs} confirmations (currently {$chainTx->confirmations})."]]);
        }

        return DB::transaction(function () use ($position, $txHash, $expectedWei, $staff, $reason, $request): CollateralPosition {
            /** @var CollateralPosition $locked */
            $locked = CollateralPosition::query()->whereKey($position->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'payout_pending') {
                throw ValidationException::withMessages(['collateral' => ['Collateral position is no longer awaiting release.']]);
            }

            $locked->release_tx_hash = $txHash;
            $locked->status = 'released';
            $locked->released_at = now();
            $locked->save();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'loan.collateral_released',
                targetType: CollateralPosition::class,
                targetId: $locked->id,
                reason: $reason,
                beforeState: ['status' => 'payout_pending'],
                afterState: ['status' => 'released', 'release_tx_hash' => $txHash, 'released_very_wei' => $expectedWei],
                request: $request,
            );

            return $locked;
        });
    }

    /**
     * @return array{rate_kobo_per_very: ?int, source: string, trade_count: int, calculated_at: ?string}
     */
    public function getValuationSummary(?int $stalePriceTtlMinutes = null): array
    {
        $ttl = $stalePriceTtlMinutes ?? (int) ($this->config->current()['stale_price_ttl_minutes'] ?? 30);
        $snapshot = $this->marketData->getCachedIndicators('24h');
        $rate = isset($snapshot['median_price_kobo']) && $snapshot['median_price_kobo'] !== null
            ? (int) $snapshot['median_price_kobo']
            : 0;
        $tradeCount = (int) ($snapshot['trade_count'] ?? 0);
        $calculatedAtIso = isset($snapshot['calculated_at']) && $snapshot['calculated_at'] !== null
            ? (string) $snapshot['calculated_at']
            : null;
        $calculatedAt = $calculatedAtIso !== null ? now()->parse($calculatedAtIso) : null;
        $isFresh = $calculatedAt !== null && $calculatedAt->greaterThanOrEqualTo(now()->subMinutes(max(1, $ttl)));

        if ($rate > 0 && $tradeCount >= 3 && $isFresh) {
            return [
                'rate_kobo_per_very' => $rate,
                'source' => 'market_24h',
                'trade_count' => $tradeCount,
                'calculated_at' => $calculatedAtIso,
            ];
        }

        $fallbackRate = (int) ($this->config->current()['fallback_rate_kobo_per_very'] ?? 0);
        if ($fallbackRate > 0) {
            return [
                'rate_kobo_per_very' => $fallbackRate,
                'source' => 'admin_fallback',
                'trade_count' => $tradeCount,
                'calculated_at' => $calculatedAtIso,
            ];
        }

        $globalRef = $this->oracle->getGlobalReference(false);
        if ((int) ($globalRef['reference_kobo_per_very'] ?? 0) > 0) {
            return [
                'rate_kobo_per_very' => (int) $globalRef['reference_kobo_per_very'],
                'source' => 'global_oracle',
                'trade_count' => $tradeCount,
                'calculated_at' => $calculatedAtIso,
            ];
        }

        return [
            'rate_kobo_per_very' => null,
            'source' => 'unavailable',
            'trade_count' => $tradeCount,
            'calculated_at' => $calculatedAtIso,
        ];
    }

    private function resolveFreshMarketRateOrFail(int $stalePriceTtlMinutes): int
    {
        $summary = $this->getValuationSummary($stalePriceTtlMinutes);
        if ($summary['rate_kobo_per_very'] === null || $summary['rate_kobo_per_very'] <= 0) {
            throw ValidationException::withMessages([
                'valuation' => ['Collateral market price feed is thin or stale and no admin fallback rate is configured.'],
            ]);
        }

        return (int) $summary['rate_kobo_per_very'];
    }

    private function assertSufficientLendingCapital(int $requiredKobo): void
    {
        $account = LedgerAccount::query()->where('code', 'lending_capital_ngn')->lockForUpdate()->first();
        $balance = $account ? $this->normalizeInt((string) $account->balance_base_units) : '0';
        if (bccomp($balance, (string) $requiredKobo, 0) < 0) {
            throw ValidationException::withMessages([
                'capital' => ['Platform NGN lending capital pool is currently insufficient for this loan amount.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function assertLoansOperational(User $user): array
    {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw new HttpException(503, 'Platform operations are currently paused for maintenance.');
        }

        $settings = $this->config->current();
        if (! (bool) $settings['loans_enabled']) {
            throw new HttpException(503, 'Collateralized VERY borrowing is coming soon once final regulatory and security reviews are complete.');
        }

        if ((int) $user->kyc_tier < (int) $settings['min_kyc_tier']) {
            throw new HttpException(403, "Minimum KYC tier {$settings['min_kyc_tier']} is required for collateral borrowing.");
        }

        return $settings;
    }

    private function isTxHashUsedElsewhere(string $txHash, string $currentTable, int $currentId): bool
    {
        if (EscrowDeposit::query()->where('tx_hash', $txHash)->exists()) {
            return true;
        }
        if (StoreOrder::query()->where('deposit_tx_hash', $txHash)->exists()) {
            return true;
        }
        if (LendingPosition::query()->where(fn ($q) => $q->where('deposit_tx_hash', $txHash)->orWhere('withdrawal_tx_hash', $txHash))->when($currentTable === 'lending_position', fn ($q) => $q->where('id', '!=', $currentId))->exists()) {
            return true;
        }
        if (CollateralPosition::query()->where(fn ($q) => $q->where('deposit_tx_hash', $txHash)->orWhere('release_tx_hash', $txHash))->when($currentTable === 'collateral_position', fn ($q) => $q->where('id', '!=', $currentId))->exists()) {
            return true;
        }

        return false;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function allocateUniqueVeryAmount(string $baseVeryWei): array
    {
        for ($i = 0; $i < 25; $i++) {
            $suffix = (string) random_int(1000, 999999);
            $candidate = bcadd($baseVeryWei, $suffix, 0);

            $used = P2POrder::query()->where('open_expected_deposit_lock', $candidate)->exists()
                || StoreOrder::query()->where('open_expected_deposit_lock', $candidate)->exists()
                || LendingPosition::query()->where('open_expected_deposit_lock', $candidate)->exists()
                || CollateralPosition::query()->where('open_expected_deposit_lock', $candidate)->exists();

            if (! $used) {
                return [$suffix, $candidate];
            }
        }

        throw ValidationException::withMessages(['collateral_very_wei' => ['Unable to allocate unique collateral deposit amount; retry.']]);
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
