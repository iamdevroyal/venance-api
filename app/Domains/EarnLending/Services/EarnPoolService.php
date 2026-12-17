<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\EarnLending\Models\CollateralPosition;
use App\Domains\EarnLending\Models\LendingPool;
use App\Domains\EarnLending\Models\LendingPosition;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\Store\Models\StoreOrder;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EarnPoolService
{
    public function __construct(
        private readonly LendingConfigService $config,
        private readonly BlockchainGatewayInterface $gateway,
        private readonly LedgerService $ledger,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPools(): array
    {
        return LendingPool::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(function (LendingPool $pool): array {
                $supplied = $this->normalizeInt((string) $pool->total_supplied_wei);
                $borrowed = $this->normalizeInt((string) $pool->total_borrowed_wei);
                $utilBps = bccomp($supplied, '0', 0) > 0
                    ? (int) bcdiv(bcmul($borrowed, '10000', 0), $supplied, 0)
                    : 0;
                $indicativeAprBps = $pool->base_apr_bps + (int) round(($utilBps / 10000) * $pool->utilization_multiplier_bps);

                return [
                    'id' => $pool->id,
                    'code' => $pool->code,
                    'name' => $pool->name,
                    'asset_code' => $pool->asset_code,
                    'pool_wallet_address' => $pool->pool_wallet_address,
                    'product_terms_version' => $pool->product_terms_version,
                    'risk_disclosure_summary' => $pool->risk_disclosure_summary,
                    'yield_model' => $pool->yield_model,
                    'base_apr_bps' => $pool->base_apr_bps,
                    'utilization_multiplier_bps' => $pool->utilization_multiplier_bps,
                    'utilization_bps' => $utilBps,
                    'current_indicative_apr_bps' => $indicativeAprBps,
                    'platform_fee_bps' => $pool->platform_fee_bps,
                    'capacity_wei' => $this->normalizeInt((string) $pool->capacity_wei),
                    'total_supplied_wei' => $supplied,
                    'total_borrowed_wei' => $borrowed,
                    'accrued_yield_wei' => $this->normalizeInt((string) $pool->accrued_yield_wei),
                    'min_deposit_wei' => $this->normalizeInt((string) $pool->min_deposit_wei),
                    'max_user_concentration_bps' => $pool->max_user_concentration_bps,
                    'lockup_days' => $pool->lockup_days,
                    'is_active' => (bool) $pool->is_active,
                ];
            })
            ->all();
    }

    public function initiateSupply(
        User $user,
        LendingPool $pool,
        string $amountWei,
        bool $acceptTerms,
        string $termsVersion,
    ): LendingPosition {
        $settings = $this->assertEarnOperational($user);
        $this->config->assertSegregatedCustody();

        if (! $pool->is_active) {
            throw ValidationException::withMessages(['pool_id' => ['Selected lending pool is inactive.']]);
        }

        if (! $acceptTerms || $termsVersion !== $pool->product_terms_version) {
            throw ValidationException::withMessages([
                'terms_version' => ["You must explicitly accept pool terms version {$pool->product_terms_version}."],
            ]);
        }

        $activeWallet = $user->activeWallet;
        if ($activeWallet === null) {
            throw ValidationException::withMessages([
                'wallet' => ['You must bind an active read-only VeryChain wallet before supplying VERY.'],
            ]);
        }

        $baseWei = trim($amountWei);
        if (! preg_match('/^\d+$/', $baseWei) || bccomp($baseWei, $this->normalizeInt((string) $pool->min_deposit_wei), 0) < 0) {
            throw ValidationException::withMessages([
                'amount_wei' => ["Supply amount must be at least {$pool->min_deposit_wei} wei."],
            ]);
        }

        [$suffix, $expectedWei] = $this->allocateUniqueVeryAmount($baseWei);

        return DB::transaction(function () use ($user, $pool, $activeWallet, $baseWei, $suffix, $expectedWei, $termsVersion): LendingPosition {
            /** @var LendingPool $lockedPool */
            $lockedPool = LendingPool::query()->whereKey($pool->id)->lockForUpdate()->firstOrFail();

            $capacity = $this->normalizeInt((string) $lockedPool->capacity_wei);
            $supplied = $this->normalizeInt((string) $lockedPool->total_supplied_wei);
            if (bccomp(bcadd($supplied, $baseWei, 0), $capacity, 0) > 0) {
                throw ValidationException::withMessages([
                    'amount_wei' => ['Supply would exceed approved lending pool capacity.'],
                ]);
            }

            $userCurrent = LendingPosition::query()
                ->where('pool_id', $lockedPool->id)
                ->where('user_id', $user->id)
                ->whereIn('status', ['active', 'withdrawal_queued'])
                ->pluck('principal_wei')
                ->reduce(fn (string $carry, mixed $v): string => bcadd($carry, $this->normalizeInt((string) $v), 0), '0');

            $maxPerUser = bcdiv(bcmul($capacity, (string) $lockedPool->max_user_concentration_bps, 0), '10000', 0);
            if (bccomp(bcadd($userCurrent, $baseWei, 0), $maxPerUser, 0) > 0) {
                throw ValidationException::withMessages([
                    'amount_wei' => ["Supply exceeds per-user pool concentration cap of {$maxPerUser} wei."],
                ]);
            }

            return LendingPosition::query()->create([
                'reference' => 'ERN-'.strtoupper(Str::random(10)),
                'user_id' => $user->id,
                'pool_id' => $lockedPool->id,
                'sender_linked_address' => strtolower($activeWallet->address),
                'base_very_amount_wei' => $baseWei,
                'unique_suffix_wei' => $suffix,
                'expected_deposit_wei' => $expectedWei,
                'open_expected_deposit_lock' => $expectedWei,
                'status' => 'awaiting_deposit',
                'terms_version' => $termsVersion,
                'consent_accepted_at' => now(),
                'deposit_deadline_at' => now()->addMinutes(30),
            ])->load('pool');
        });
    }

    public function confirmSupplyDepositHash(User $user, LendingPosition $position, string $rawTxHash): LendingPosition
    {
        if ((int) $position->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this lending position.');
        }

        $this->assertEarnOperational($user);
        $this->config->assertSegregatedCustody();

        $txHash = strtolower(trim($rawTxHash));
        if (! preg_match('/^0x[0-9a-f]{64}$/', $txHash)) {
            throw ValidationException::withMessages(['tx_hash' => ['Provide a valid 66-character VeryChain tx hash (0x...).']]);
        }

        if ($this->isTxHashUsedElsewhere($txHash, 'lending_position', $position->id)) {
            RiskAlert::query()->create([
                'user_id' => $user->id,
                'alert_type' => 'duplicate_tx_hash_attempt',
                'severity' => 'high',
                'status' => 'open',
                'details' => ['tx_hash' => $txHash, 'lending_position_id' => $position->id],
            ]);

            throw ValidationException::withMessages(['tx_hash' => ['This transaction hash is already allocated to another deposit.']]);
        }

        $fresh = LendingPosition::query()->with('pool')->findOrFail($position->id);
        if (in_array($fresh->status, ['active', 'withdrawal_queued', 'withdrawn'], true)) {
            return $fresh;
        }

        if ($fresh->status !== 'awaiting_deposit' || $fresh->deposit_deadline_at->isPast()) {
            throw ValidationException::withMessages(['position' => ['Lending position is expired or cannot accept a deposit.']]);
        }

        $chainTx = $this->gateway->getTransactionDetails($txHash);
        if ($chainTx === null) {
            throw ValidationException::withMessages(['tx_hash' => ['Transaction not yet found on VeryChain RPC.']]);
        }

        $requiredChainId = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613));
        if ($chainTx->chainId !== $requiredChainId || $chainTx->receiptSucceeded !== true) {
            throw ValidationException::withMessages(['tx_hash' => ['Transaction failed or does not match VeryChain Chain ID 4613.']]);
        }

        if (strtolower((string) ($chainTx->toAddress ?? '')) !== strtolower($fresh->pool->pool_wallet_address)) {
            throw ValidationException::withMessages([
                'tx_hash' => ['Deposit recipient must match the segregated Earn pool wallet address (never P2P escrow).'],
            ]);
        }

        if (strtolower($chainTx->fromAddress) !== strtolower($fresh->sender_linked_address)) {
            RiskAlert::query()->create([
                'user_id' => $user->id,
                'alert_type' => 'earn_wrong_sender_deposit',
                'severity' => 'high',
                'status' => 'open',
                'details' => ['lending_position_id' => $fresh->id, 'tx_hash' => $txHash],
            ]);

            throw ValidationException::withMessages(['tx_hash' => ['Deposit sender does not match your linked VeryChain wallet.']]);
        }

        $expectedWei = $this->normalizeInt((string) $fresh->expected_deposit_wei);
        if (bccomp($chainTx->value->toWei(), $expectedWei, 0) !== 0) {
            throw ValidationException::withMessages(['tx_hash' => ["Expected exact deposit {$expectedWei} wei."]]);
        }

        $requiredConfs = max(1, PlatformSettingsCatalog::int('verychain_confirmations_required', (int) config('verychain.confirmations_required', 12)));
        if ($chainTx->confirmations < $requiredConfs) {
            throw ValidationException::withMessages(['tx_hash' => ["Needs {$requiredConfs} confirmations (currently {$chainTx->confirmations})."]]);
        }

        return DB::transaction(function () use ($fresh, $user, $txHash, $expectedWei): LendingPosition {
            /** @var LendingPosition $lockedPos */
            $lockedPos = LendingPosition::query()->whereKey($fresh->id)->lockForUpdate()->firstOrFail();
            if ($lockedPos->status !== 'awaiting_deposit') {
                return $lockedPos->load('pool');
            }

            /** @var LendingPool $lockedPool */
            $lockedPool = LendingPool::query()->whereKey($lockedPos->pool_id)->lockForUpdate()->firstOrFail();

            $journal = $this->ledger->postJournal(
                idempotencyKey: "earn_supply:{$lockedPos->id}:{$txHash}",
                description: "VERY Earn pool supply {$lockedPos->reference}",
                lines: [
                    new LedgerPostingLine('earn_pool_asset_very', EntryDirection::Debit, AssetCode::VERY, $expectedWei),
                    new LedgerPostingLine('earn_user_principal_liability', EntryDirection::Credit, AssetCode::VERY, $expectedWei),
                ],
                referenceType: LendingPosition::class,
                referenceId: (string) $lockedPos->id,
                postedByType: User::class,
                postedById: (int) $user->id,
            );

            $now = now();
            $lockedPos->deposit_tx_hash = $txHash;
            $lockedPos->open_expected_deposit_lock = null;
            $lockedPos->principal_wei = $expectedWei;
            $lockedPos->status = 'active';
            $lockedPos->funded_at = $now;
            $lockedPos->unlocks_at = $now->copy()->addDays($lockedPool->lockup_days);
            $lockedPos->deposit_journal_id = $journal->id;
            $lockedPos->save();

            $lockedPool->total_supplied_wei = bcadd(
                $this->normalizeInt((string) $lockedPool->total_supplied_wei),
                $expectedWei,
                0,
            );
            $lockedPool->save();

            return $lockedPos->load('pool');
        });
    }

    public function requestWithdrawal(User $user, LendingPosition $position, string $idempotencyKey): LendingPosition
    {
        if ((int) $position->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this lending position.');
        }

        $this->assertEarnOperational($user);

        return DB::transaction(function () use ($position, $user, $idempotencyKey): LendingPosition {
            /** @var LendingPosition $lockedPos */
            $lockedPos = LendingPosition::query()->whereKey($position->id)->lockForUpdate()->firstOrFail();

            if ($lockedPos->status === 'withdrawn') {
                return $lockedPos->load('pool');
            }

            if (! in_array($lockedPos->status, ['active', 'withdrawal_queued'], true)) {
                throw ValidationException::withMessages(['position' => ["Position status {$lockedPos->status} cannot withdraw."]]);
            }

            if ($lockedPos->unlocks_at !== null && $lockedPos->unlocks_at->isFuture()) {
                throw ValidationException::withMessages([
                    'position' => ["Position is within lock-up until {$lockedPos->unlocks_at->toIso8601String()}."],
                ]);
            }

            /** @var LendingPool $lockedPool */
            $lockedPool = LendingPool::query()->whereKey($lockedPos->pool_id)->lockForUpdate()->firstOrFail();

            $principal = $this->normalizeInt((string) $lockedPos->principal_wei);
            $yield = $this->normalizeInt((string) $lockedPos->accrued_yield_wei);
            $totalPayout = bcadd($principal, $yield, 0);

            $supplied = $this->normalizeInt((string) $lockedPool->total_supplied_wei);
            $borrowed = $this->normalizeInt((string) $lockedPool->total_borrowed_wei);
            $availableHeadroom = bcsub($supplied, $borrowed, 0);

            if (bccomp($availableHeadroom, $principal, 0) < 0) {
                $lockedPos->status = 'withdrawal_queued';
                $lockedPos->withdrawal_requested_at = $lockedPos->withdrawal_requested_at ?? now();
                $lockedPos->save();

                return $lockedPos->load('pool');
            }

            $lines = [
                new LedgerPostingLine('earn_user_principal_liability', EntryDirection::Debit, AssetCode::VERY, $principal),
                new LedgerPostingLine('earn_pool_asset_very', EntryDirection::Credit, AssetCode::VERY, $totalPayout),
            ];
            if (bccomp($yield, '0', 0) > 0) {
                $lines[] = new LedgerPostingLine('earn_user_yield_payable', EntryDirection::Debit, AssetCode::VERY, $yield);
            }

            $journal = $this->ledger->postJournal(
                idempotencyKey: "earn_withdraw:{$lockedPos->id}:{$idempotencyKey}",
                description: "VERY Earn pool withdrawal {$lockedPos->reference}",
                lines: $lines,
                referenceType: LendingPosition::class,
                referenceId: (string) $lockedPos->id,
                postedByType: User::class,
                postedById: (int) $user->id,
            );

            $lockedPool->total_supplied_wei = bcsub($supplied, $principal, 0);
            $lockedPool->save();

            $lockedPos->withdrawn_wei = $totalPayout;
            $lockedPos->status = 'payout_pending';
            $lockedPos->withdrawal_requested_at = $lockedPos->withdrawal_requested_at ?? now();
            $lockedPos->withdrawal_journal_id = $journal->id;
            $lockedPos->save();

            return $lockedPos->load('pool');
        });
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    public function updatePool(
        LendingPool $pool,
        array $updates,
        StaffUser $staff,
        string $reason,
        ?Request $request = null,
    ): LendingPool {
        return DB::transaction(function () use ($pool, $updates, $staff, $reason, $request): LendingPool {
            /** @var LendingPool $locked */
            $locked = LendingPool::query()->whereKey($pool->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();

            foreach ([
                'base_apr_bps',
                'utilization_multiplier_bps',
                'platform_fee_bps',
                'capacity_wei',
                'min_deposit_wei',
                'max_user_concentration_bps',
                'lockup_days',
                'is_active',
            ] as $field) {
                if (array_key_exists($field, $updates)) {
                    $locked->{$field} = $updates[$field];
                }
            }
            $locked->save();

            if (array_key_exists('platform_fee_bps', $updates)) {
                SystemSetting::query()->updateOrCreate(
                    ['key' => 'earn_platform_fee_bps'],
                    [
                        'value' => (string) $updates['platform_fee_bps'],
                        'value_type' => 'integer',
                        'updated_by_staff_id' => $staff->id,
                    ],
                );
            }

            app(AdminAuditService::class)->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'earn.pool_updated',
                targetType: LendingPool::class,
                targetId: $locked->id,
                reason: $reason,
                beforeState: $before,
                afterState: $locked->fresh()->toArray(),
                request: $request,
            );

            return $locked->fresh();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function adjustTreasuryYieldReserve(
        string $operation,
        string $amountWei,
        StaffUser $staff,
        string $reason,
        string $idempotencyKey,
        ?Request $request = null,
    ): array {
        $cleanWei = $this->normalizeInt($amountWei);
        if (! in_array($operation, ['deposit', 'withdraw'], true) || bccomp($cleanWei, '0', 0) <= 0) {
            throw ValidationException::withMessages(['amount_wei' => ['Specify positive amount_wei for Earn treasury reserve.']]);
        }

        return DB::transaction(function () use ($operation, $cleanWei, $staff, $reason, $idempotencyKey, $request): array {
            $acct = LedgerAccount::query()->where('code', 'earn_yield_reserve_very')->lockForUpdate()->firstOrFail();
            $beforeBal = $this->normalizeInt((string) $acct->balance_base_units);

            if ($operation === 'withdraw' && bccomp($beforeBal, $cleanWei, 0) < 0) {
                throw ValidationException::withMessages(['amount_wei' => ['Insufficient Earn treasury yield reserve balance for withdrawal.']]);
            }

            $lines = $operation === 'deposit'
                ? [
                    new LedgerPostingLine('earn_pool_asset_very', EntryDirection::Debit, AssetCode::VERY, $cleanWei),
                    new LedgerPostingLine('earn_yield_reserve_very', EntryDirection::Credit, AssetCode::VERY, $cleanWei),
                ]
                : [
                    new LedgerPostingLine('earn_yield_reserve_very', EntryDirection::Debit, AssetCode::VERY, $cleanWei),
                    new LedgerPostingLine('earn_pool_asset_very', EntryDirection::Credit, AssetCode::VERY, $cleanWei),
                ];

            $journal = $this->ledger->postJournal(
                idempotencyKey: "earn_treasury_reserve:{$operation}:{$idempotencyKey}",
                description: "Earn treasury yield reserve {$operation}: {$reason}",
                lines: $lines,
                referenceType: LedgerAccount::class,
                referenceId: (string) $acct->id,
                postedByType: StaffUser::class,
                postedById: (int) $staff->id,
            );

            $afterBal = $this->normalizeInt((string) $acct->fresh()->balance_base_units);

            app(AdminAuditService::class)->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: "earn.treasury_reserve_{$operation}",
                targetType: LedgerAccount::class,
                targetId: 'earn_yield_reserve_very',
                reason: $reason,
                beforeState: ['balance_wei' => $beforeBal],
                afterState: ['balance_wei' => $afterBal, 'journal_id' => $journal->id],
                request: $request,
            );

            return [
                'account_code' => 'earn_yield_reserve_very',
                'balance_wei' => $afterBal,
                'journal_id' => $journal->id,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function accrueDailyTreasuryYield(?int $staffId = null, ?string $dateKey = null): array
    {
        $dayKey = $dateKey ?: now()->utc()->toDateString();
        $positions = LendingPosition::query()->where('status', 'active')->orderBy('id')->get();
        $credited = 0;
        $skipped = 0;
        $insufficientReserve = false;

        foreach ($positions as $pos) {
            $principal = $this->normalizeInt((string) $pos->principal_wei);
            if (bccomp($principal, '0', 0) <= 0) {
                $skipped++;
                continue;
            }

            $idempKey = "earn_daily_yield:{$dayKey}:{$pos->id}";
            $outcome = DB::transaction(function () use ($pos, $principal, $dayKey, $idempKey, $staffId): string {
                /** @var LendingPosition|null $lockedPos */
                $lockedPos = LendingPosition::query()->whereKey($pos->id)->lockForUpdate()->first();
                if ($lockedPos === null || $lockedPos->status !== 'active') {
                    return 'skip';
                }

                /** @var LendingPool|null $pool */
                $pool = LendingPool::query()->whereKey($lockedPos->pool_id)->first();
                if ($pool === null) {
                    return 'skip';
                }

                if (\App\Domains\Ledger\Models\LedgerJournal::query()->where('idempotency_key', $idempKey)->exists()) {
                    return 'skip';
                }

                $supplied = $this->normalizeInt((string) $pool->total_supplied_wei);
                $borrowed = $this->normalizeInt((string) $pool->total_borrowed_wei);
                $utilBps = bccomp($supplied, '0', 0) > 0
                    ? (int) bcdiv(bcmul($borrowed, '10000', 0), $supplied, 0)
                    : 0;
                $indicativeAprBps = $pool->base_apr_bps + (int) round(($utilBps / 10000) * $pool->utilization_multiplier_bps);
                if ($indicativeAprBps <= 0) {
                    return 'skip';
                }

                $annualGross = bcdiv(bcmul($principal, (string) $indicativeAprBps, 0), '10000', 0);
                $grossWei = bcdiv($annualGross, '365', 0);
                if (bccomp($grossWei, '0', 0) <= 0) {
                    return 'skip';
                }

                $feeBpsRow = SystemSetting::query()->where('key', 'earn_platform_fee_bps')->first();
                $feeBps = max(0, min(5000, $feeBpsRow && is_numeric($feeBpsRow->value) ? (int) $feeBpsRow->value : (int) $pool->platform_fee_bps));
                $feeWei = bcdiv(bcmul($grossWei, (string) $feeBps, 0), '10000', 0);
                $netWei = bcsub($grossWei, $feeWei, 0);

                $reserve = LedgerAccount::query()->where('code', 'earn_yield_reserve_very')->lockForUpdate()->firstOrFail();
                if (bccomp($this->normalizeInt((string) $reserve->balance_base_units), $grossWei, 0) < 0) {
                    return 'insufficient';
                }

                $lines = [
                    new LedgerPostingLine('earn_yield_reserve_very', EntryDirection::Debit, AssetCode::VERY, $grossWei),
                ];
                if (bccomp($netWei, '0', 0) > 0) {
                    $lines[] = new LedgerPostingLine('earn_user_yield_payable', EntryDirection::Credit, AssetCode::VERY, $netWei);
                }
                if (bccomp($feeWei, '0', 0) > 0) {
                    $lines[] = new LedgerPostingLine('earn_fee_revenue_very', EntryDirection::Credit, AssetCode::VERY, $feeWei);
                }

                $this->ledger->postJournal(
                    idempotencyKey: $idempKey,
                    description: "Daily Earn yield accrual ({$dayKey}) for position #{$lockedPos->id}",
                    lines: $lines,
                    referenceType: LendingPosition::class,
                    referenceId: (string) $lockedPos->id,
                    postedByType: $staffId ? StaffUser::class : 'System',
                    postedById: $staffId,
                );

                $lockedPos->accrued_yield_wei = bcadd($this->normalizeInt((string) $lockedPos->accrued_yield_wei), $netWei, 0);
                $lockedPos->save();

                LendingPool::query()->whereKey($pool->id)->update([
                    'accrued_yield_wei' => bcadd($this->normalizeInt((string) $pool->accrued_yield_wei), $netWei, 0),
                ]);

                return 'credited';
            });

            if ($outcome === 'credited') {
                $credited++;
            } elseif ($outcome === 'insufficient') {
                $insufficientReserve = true;
                $skipped++;
            } else {
                $skipped++;
            }
        }

        if ($insufficientReserve) {
            RiskAlert::query()->create([
                'alert_type' => 'earn_treasury_yield_reserve_low',
                'severity' => 'high',
                'status' => 'open',
                'details' => ['date' => $dayKey, 'credited' => $credited, 'skipped' => $skipped],
            ]);
        }

        return ['date' => $dayKey, 'credited' => $credited, 'skipped' => $skipped, 'insufficient_reserve' => $insufficientReserve];
    }

    public function manualSettleWithdrawal(
        LendingPosition $position,
        string $rawTxHash,
        StaffUser $staff,
        string $reason,
        ?Request $request = null,
    ): LendingPosition {
        $txHash = strtolower(trim($rawTxHash));
        if (! preg_match('/^0x[0-9a-f]{64}$/', $txHash)) {
            throw ValidationException::withMessages(['tx_hash' => ['Provide a valid 66-character VeryChain tx hash (0x...).']]);
        }

        if ($position->status === 'withdrawn' && $position->withdrawal_tx_hash === $txHash) {
            return $position->load('pool');
        }

        if ($position->status !== 'payout_pending') {
            throw ValidationException::withMessages(['position' => ["Position status {$position->status} is not awaiting manual Earn payout settlement."]]);
        }

        if ($this->isTxHashUsedElsewhere($txHash, 'lending_position', $position->id)) {
            throw ValidationException::withMessages(['tx_hash' => ['This transaction hash is already allocated elsewhere.']]);
        }

        $earnPoolAddress = $this->config->current()['custody_segregation']['earn_pool_address'];
        $expectedWei = $this->normalizeInt((string) $position->withdrawn_wei);
        $chainTx = $this->gateway->getTransactionDetails($txHash);
        if ($chainTx === null) {
            throw ValidationException::withMessages(['tx_hash' => ['Payout transaction not yet found on VeryChain RPC.']]);
        }

        $requiredChainId = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('venance.verychain.chain_id', 4613));
        if ($chainTx->chainId !== $requiredChainId || ! $chainTx->receiptSucceeded) {
            throw ValidationException::withMessages(['tx_hash' => ['Payout transaction failed or does not match VeryChain Chain ID 4613.']]);
        }
        if (strtolower($chainTx->fromAddress) !== strtolower($earnPoolAddress)) {
            throw ValidationException::withMessages(['tx_hash' => ['Payout must originate from the segregated EARN_POOL_ADDRESS.']]);
        }
        if (strtolower($chainTx->toAddress ?? '') !== strtolower($position->sender_linked_address)) {
            throw ValidationException::withMessages(['tx_hash' => ['Payout destination does not match customer linked wallet.']]);
        }
        if ($chainTx->value->toWei() !== $expectedWei) {
            throw ValidationException::withMessages(['tx_hash' => ["Payout amount mismatch: expected exact {$expectedWei} wei."]]);
        }
        $requiredConfs = max(1, PlatformSettingsCatalog::int('verychain_confirmations_required', (int) config('venance.verychain.confirmations_required', 12)));
        if ($chainTx->confirmations < $requiredConfs) {
            throw ValidationException::withMessages(['tx_hash' => ["Transaction needs {$requiredConfs} confirmations (currently {$chainTx->confirmations})."]]);
        }

        return DB::transaction(function () use ($position, $txHash, $expectedWei, $staff, $reason, $request): LendingPosition {
            /** @var LendingPosition $locked */
            $locked = LendingPosition::query()->whereKey($position->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'payout_pending') {
                throw ValidationException::withMessages(['position' => ['Earn withdrawal is no longer awaiting settlement.']]);
            }

            $locked->withdrawal_tx_hash = $txHash;
            $locked->status = 'withdrawn';
            $locked->withdrawn_at = now();
            $locked->save();

            app(AdminAuditService::class)->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'earn.withdrawal_settled',
                targetType: LendingPosition::class,
                targetId: $locked->id,
                reason: $reason,
                beforeState: ['status' => 'payout_pending'],
                afterState: ['status' => 'withdrawn', 'withdrawal_tx_hash' => $txHash, 'withdrawn_wei' => $expectedWei],
                request: $request,
            );

            return $locked->load('pool');
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function assertEarnOperational(User $user): array
    {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw new HttpException(503, 'Platform operations are currently paused for maintenance.');
        }

        $settings = $this->config->current();
        if (! (bool) $settings['earn_enabled']) {
            throw new HttpException(503, 'VERY Earn pools are coming soon once final regulatory reviews are complete.');
        }

        if ((int) $user->kyc_tier < (int) $settings['min_kyc_tier']) {
            throw new HttpException(403, "Minimum KYC tier {$settings['min_kyc_tier']} is required for VERY Earn.");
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

        throw ValidationException::withMessages(['amount_wei' => ['Unable to allocate unique deposit amount; retry.']]);
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
