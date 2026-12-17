<?php

declare(strict_types=1);

namespace App\Domains\Swaps\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\MarketData\Services\MarketDataService;
use App\Domains\PaymentVerification\Contracts\PaymentGatewayInterface;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\Swaps\Contracts\LiquidityProviderInterface;
use App\Domains\Swaps\Models\LiquiditySource;
use App\Domains\Swaps\Models\SwapExecution;
use App\Domains\Swaps\Models\SwapQuote;
use App\Domains\WalletRegistry\Services\WalletRegistryService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SwapService
{
    private const string WEI_PER_VERY = '1000000000000000000';

    public function __construct(
        private readonly SwapConfigService $config,
        private readonly LiquidityProviderInterface $liquidity,
        private readonly LedgerService $ledger,
        private readonly MarketDataService $marketData,
        private readonly PaymentGatewayInterface $paymentGateway,
    ) {
    }

    public function requestQuote(
        User $user,
        string $fromAsset,
        string $toAsset,
        string $inputAmountBaseUnits,
    ): SwapQuote {
        $settings = $this->assertSwapsOperational($user);

        $from = strtoupper(trim($fromAsset));
        $to = strtoupper(trim($toAsset));
        $pair = "{$from}/{$to}";

        if (! in_array($pair, ['VERY/NGN', 'NGN/VERY'], true)) {
            throw ValidationException::withMessages([
                'pair' => ["Unsupported swap pair {$pair}. Only VERY <-> NGN swaps are enabled."],
            ]);
        }

        $input = trim($inputAmountBaseUnits);
        if (! preg_match('/^\d+$/', $input) || bccomp($input, '0', 0) <= 0) {
            throw ValidationException::withMessages([
                'input_amount_base_units' => ['Input amount must be a positive integer in base units (wei or kobo).'],
            ]);
        }

        $outputSource = $this->liquidity->getActiveSourceForAsset($to);
        $rateKoboPerVery = $this->resolveAndVerifyRate($outputSource, (int) $settings['max_deviation_bps']);

        $feeBps = (int) $settings['fee_bps'];
        if ($from === 'VERY') {
            $veryQuantityWei = $input;
            $grossOutput = bcdiv(bcmul($input, (string) $rateKoboPerVery, 0), self::WEI_PER_VERY, 0);
            $feeAsset = 'NGN';
        } else {
            $grossOutput = bcdiv(bcmul($input, self::WEI_PER_VERY, 0), (string) $rateKoboPerVery, 0);
            $veryQuantityWei = $grossOutput;
            $feeAsset = 'VERY';
        }

        $minVeryWei = (string) $settings['min_very_wei'];
        $maxVeryWei = (string) $settings['max_very_wei'];
        if (bccomp($veryQuantityWei, $minVeryWei, 0) < 0 || bccomp($veryQuantityWei, $maxVeryWei, 0) > 0) {
            throw ValidationException::withMessages([
                'input_amount_base_units' => ["Swap VERY quantity ({$veryQuantityWei} wei) is outside permitted bounds [{$minVeryWei}, {$maxVeryWei}]."],
            ]);
        }

        $feeBaseUnits = bcdiv(bcmul($grossOutput, (string) $feeBps, 0), '10000', 0);
        $netOutput = bcsub($grossOutput, $feeBaseUnits, 0);
        if (bccomp($netOutput, '0', 0) <= 0) {
            throw ValidationException::withMessages([
                'input_amount_base_units' => ['Input amount is too small to produce a positive net swap payout.'],
            ]);
        }

        $ttlSeconds = max(5, (int) $settings['quote_ttl_seconds']);

        return DB::transaction(function () use (
            $user,
            $outputSource,
            $from,
            $to,
            $rateKoboPerVery,
            $input,
            $grossOutput,
            $feeBaseUnits,
            $netOutput,
            $feeAsset,
            $ttlSeconds,
        ): SwapQuote {
            /** @var LiquiditySource $lockedSource */
            $lockedSource = LiquiditySource::query()->whereKey($outputSource->id)->lockForUpdate()->firstOrFail();

            if (! $lockedSource->is_active) {
                throw ValidationException::withMessages([
                    'liquidity' => ["Liquidity source {$lockedSource->code} is inactive."],
                ]);
            }

            $this->liquidity->reserve($lockedSource, $netOutput);

            return SwapQuote::query()->create([
                'reference' => 'SWQ-'.strtoupper(Str::random(10)),
                'user_id' => $user->id,
                'liquidity_source_id' => $lockedSource->id,
                'from_asset' => $from,
                'to_asset' => $to,
                'rate_kobo_per_very' => $rateKoboPerVery,
                'input_amount_base_units' => $input,
                'gross_output_base_units' => $grossOutput,
                'fee_base_units' => $feeBaseUnits,
                'net_output_base_units' => $netOutput,
                'fee_asset' => $feeAsset,
                'reserved_amount_base_units' => $netOutput,
                'reserved_asset' => $to,
                'status' => 'active',
                'expires_at' => now()->addSeconds($ttlSeconds),
            ]);
        });
    }

    public function executeQuote(
        User $user,
        SwapQuote $quote,
        string $idempotencyKey,
        ?string $destinationAddress = null,
        ?int $payoutAccountId = null,
    ): SwapExecution {
        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Idempotency key is required to execute a swap quote.'],
            ]);
        }

        $existing = SwapExecution::query()
            ->where('idempotency_key', $trimmedKey)
            ->with(['quote', 'ledgerJournal'])
            ->first();

        if ($existing !== null) {
            if ((int) $existing->user_id !== (int) $user->id) {
                throw new HttpException(403, 'Idempotency key belongs to another customer.');
            }
            if ((int) $existing->quote_id !== (int) $quote->id) {
                throw ValidationException::withMessages([
                    'idempotency_key' => ['Idempotency key was already used for a different swap quote.'],
                ]);
            }

            return $existing;
        }

        $this->assertSwapsOperational($user);

        if ((int) $quote->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this swap quote.');
        }

        $normalizedDestAddress = null;
        $validatedPayoutAccount = null;

        if ($quote->to_asset === 'VERY') {
            $normalizedDestAddress = strtolower(trim((string) $destinationAddress));
            if (! preg_match('/^0x[0-9a-f]{40}$/', $normalizedDestAddress) || $normalizedDestAddress === WalletRegistryService::ZERO_ADDRESS) {
                throw ValidationException::withMessages([
                    'destination_address' => ['A valid non-zero VeryChain receiving address is required for NGN -> VERY swaps.'],
                ]);
            }
        } else {
            if ($payoutAccountId === null) {
                throw ValidationException::withMessages([
                    'payout_account_id' => ['A verified KYC name-matched NGN payout account is required for VERY -> NGN swaps.'],
                ]);
            }

            $validatedPayoutAccount = UserPayoutAccount::query()
                ->whereKey($payoutAccountId)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->first();

            if ($validatedPayoutAccount === null || ! $validatedPayoutAccount->is_verified || ! $validatedPayoutAccount->kyc_name_matched) {
                throw ValidationException::withMessages([
                    'payout_account_id' => ['Selected NGN payout account must be active, verified, and KYC name-matched.'],
                ]);
            }
        }

        // Pre-commit expiry release so expired quote reservations return cleanly even though we reject execution.
        $freshCheck = SwapQuote::query()->findOrFail($quote->id);
        if ($freshCheck->status === 'active' && $freshCheck->expires_at->isPast()) {
            $this->releaseSingleExpiredQuote($freshCheck);

            throw ValidationException::withMessages([
                'quote' => ['Swap quote has expired and its reserved liquidity has been released.'],
            ]);
        }

        $execution = DB::transaction(function () use (
            $user,
            $quote,
            $trimmedKey,
            $normalizedDestAddress,
            $validatedPayoutAccount,
        ): SwapExecution {
            $existingLocked = SwapExecution::query()
                ->where('idempotency_key', $trimmedKey)
                ->with(['quote', 'ledgerJournal'])
                ->first();

            if ($existingLocked !== null) {
                return $existingLocked;
            }

            /** @var SwapQuote $lockedQuote */
            $lockedQuote = SwapQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();

            if ($lockedQuote->status !== 'active') {
                throw ValidationException::withMessages([
                    'quote' => ["Swap quote is {$lockedQuote->status} and cannot be executed."],
                ]);
            }

            if ($lockedQuote->expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'quote' => ['Swap quote has expired.'],
                ]);
            }

            $inputSource = $this->liquidity->getActiveSourceForAsset($lockedQuote->from_asset);

            /** @var array<int, LiquiditySource> $sources */
            $sources = LiquiditySource::query()
                ->whereIn('id', [$lockedQuote->liquidity_source_id, $inputSource->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var LiquiditySource $lockedOutputSource */
            $lockedOutputSource = $sources->get($lockedQuote->liquidity_source_id);
            /** @var LiquiditySource $lockedInputSource */
            $lockedInputSource = $sources->get($inputSource->id);

            $reservedOutput = $this->normalizeInt((string) $lockedQuote->reserved_amount_base_units);
            $receivedInput = $this->normalizeInt((string) $lockedQuote->input_amount_base_units);
            $grossOutput = $this->normalizeInt((string) $lockedQuote->gross_output_base_units);
            $feeAmount = $this->normalizeInt((string) $lockedQuote->fee_base_units);

            $this->liquidity->consumeReservationAndCreditInput(
                outputSource: $lockedOutputSource,
                inputSource: $lockedInputSource,
                reservedOutputBaseUnits: $reservedOutput,
                receivedInputBaseUnits: $receivedInput,
            );

            $lines = $this->buildLedgerLines($lockedQuote, $receivedInput, $grossOutput, $feeAmount, $reservedOutput);

            $journal = $this->ledger->postJournal(
                idempotencyKey: "swap_exec:{$trimmedKey}",
                description: "Instant swap {$lockedQuote->from_asset}->{$lockedQuote->to_asset} ({$lockedQuote->reference})",
                lines: $lines,
                referenceType: SwapQuote::class,
                referenceId: (string) $lockedQuote->id,
                postedByType: User::class,
                postedById: (int) $user->id,
            );

            $now = now();
            $lockedQuote->status = 'executed';
            $lockedQuote->executed_at = $now;
            $lockedQuote->save();

            $settlementRef = $this->liquidity->buildSettlementReference($lockedQuote);
            if ($lockedQuote->to_asset === 'NGN' && $validatedPayoutAccount !== null && strtolower(PlatformSettingsCatalog::string('payment_gateway_driver', (string) config('venance.payment.gateway_driver', 'sandbox'))) === 'paystack') {
                $transfer = $this->paymentGateway->sendNgnPayout(
                    bankCode: $validatedPayoutAccount->bank_code,
                    accountNumber: $validatedPayoutAccount->account_number,
                    accountName: $validatedPayoutAccount->account_name,
                    amountKobo: (int) $reservedOutput,
                    reference: 'swp_'.strtolower($lockedQuote->reference),
                    reason: "Venance Instant Swap {$lockedQuote->reference}",
                );
                $settlementRef = $transfer->transferCode ?: $transfer->reference;
            }

            $execution = SwapExecution::query()->create([
                'reference' => 'SWE-'.strtoupper(Str::random(10)),
                'quote_id' => $lockedQuote->id,
                'user_id' => $user->id,
                'liquidity_source_id' => $lockedOutputSource->id,
                'idempotency_key' => $trimmedKey,
                'destination_address' => $normalizedDestAddress,
                'payout_account_id' => $validatedPayoutAccount?->id,
                'status' => 'completed',
                'settlement_reference' => $settlementRef,
                'ledger_journal_id' => $journal->id,
                'completed_at' => $now,
            ]);

            return $execution->load(['quote', 'ledgerJournal']);
        });

        $this->marketData->invalidateAndRefresh();

        return $execution;
    }

    public function releaseExpiredQuotes(): int
    {
        $expiredIds = SwapQuote::query()
            ->where('status', 'active')
            ->where('expires_at', '<=', now())
            ->pluck('id');

        $released = 0;
        foreach ($expiredIds as $quoteId) {
            $didRelease = DB::transaction(function () use ($quoteId): bool {
                /** @var SwapQuote|null $locked */
                $locked = SwapQuote::query()->whereKey($quoteId)->lockForUpdate()->first();
                if ($locked === null || $locked->status !== 'active' || ! $locked->expires_at->isPast()) {
                    return false;
                }

                /** @var LiquiditySource $source */
                $source = LiquiditySource::query()->whereKey($locked->liquidity_source_id)->lockForUpdate()->firstOrFail();

                $this->liquidity->releaseReservation(
                    $source,
                    $this->normalizeInt((string) $locked->reserved_amount_base_units),
                );

                $locked->status = 'expired';
                $locked->save();

                return true;
            });

            if ($didRelease) {
                $released++;
            }
        }

        return $released;
    }

    private function releaseSingleExpiredQuote(SwapQuote $quote): void
    {
        DB::transaction(function () use ($quote): void {
            /** @var SwapQuote|null $locked */
            $locked = SwapQuote::query()->whereKey($quote->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'active' || ! $locked->expires_at->isPast()) {
                return;
            }

            /** @var LiquiditySource $source */
            $source = LiquiditySource::query()->whereKey($locked->liquidity_source_id)->lockForUpdate()->firstOrFail();

            $this->liquidity->releaseReservation(
                $source,
                $this->normalizeInt((string) $locked->reserved_amount_base_units),
            );

            $locked->status = 'expired';
            $locked->save();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function assertSwapsOperational(User $user): array
    {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw new HttpException(503, 'Platform operations are currently paused for maintenance.');
        }

        $settings = $this->config->current();
        if (! (bool) $settings['enabled']) {
            throw new HttpException(503, 'Instant swaps are temporarily unavailable. Please use the P2P Marketplace to buy or sell VERY.');
        }

        if ((int) $user->kyc_tier < (int) $settings['min_kyc_tier']) {
            throw new HttpException(
                403,
                "Minimum KYC tier {$settings['min_kyc_tier']} is required to access instant swaps.",
            );
        }

        return $settings;
    }

    private function resolveAndVerifyRate(LiquiditySource $outputSource, int $maxDeviationBps): int
    {
        $snapshot = $this->marketData->getCachedIndicators('24h');
        $marketMedian = isset($snapshot['median_price_kobo']) && $snapshot['median_price_kobo'] !== null
            ? (int) $snapshot['median_price_kobo']
            : null;
        $tradeCount = (int) ($snapshot['trade_count'] ?? 0);

        $offeredRate = $outputSource->indicative_rate_kobo_per_very !== null && (int) $outputSource->indicative_rate_kobo_per_very > 0
            ? (int) $outputSource->indicative_rate_kobo_per_very
            : null;

        if ($offeredRate === null) {
            if ($marketMedian !== null && $marketMedian > 0 && $tradeCount >= 3) {
                $offeredRate = $marketMedian;
            } else {
                throw ValidationException::withMessages([
                    'rate' => ['No live swap rate or healthy market price reference is currently available.'],
                ]);
            }
        }

        if ($marketMedian !== null && $marketMedian > 0 && $tradeCount >= 3) {
            $deviationBps = (int) round((abs($offeredRate - $marketMedian) / $marketMedian) * 10000);
            if ($deviationBps > $maxDeviationBps) {
                RiskAlert::query()->create([
                    'alert_type' => 'swap_rate_deviation_exceeded',
                    'severity' => 'high',
                    'status' => 'open',
                    'details' => [
                        'source_code' => $outputSource->code,
                        'offered_rate_kobo_per_very' => $offeredRate,
                        'market_median_kobo' => $marketMedian,
                        'deviation_bps' => $deviationBps,
                        'max_deviation_bps' => $maxDeviationBps,
                    ],
                ]);

                throw ValidationException::withMessages([
                    'rate' => ["Swap quote rejected by deviation circuit breaker ({$deviationBps} bps > {$maxDeviationBps} bps)."],
                ]);
            }
        }

        return $offeredRate;
    }

    /**
     * @return list<LedgerPostingLine>
     */
    private function buildLedgerLines(
        SwapQuote $quote,
        string $receivedInput,
        string $grossOutput,
        string $feeAmount,
        string $netOutput,
    ): array {
        if ($quote->from_asset === 'VERY') {
            $lines = [
                new LedgerPostingLine('swap_inventory_very', EntryDirection::Debit, AssetCode::VERY, $receivedInput),
                new LedgerPostingLine('swap_position_clearing_very', EntryDirection::Credit, AssetCode::VERY, $receivedInput),
                new LedgerPostingLine('swap_position_clearing_ngn', EntryDirection::Debit, AssetCode::NGN, $grossOutput),
                new LedgerPostingLine('swap_inventory_ngn', EntryDirection::Credit, AssetCode::NGN, $netOutput),
            ];

            if (bccomp($feeAmount, '0', 0) > 0) {
                $lines[] = new LedgerPostingLine('swap_fee_revenue_ngn', EntryDirection::Credit, AssetCode::NGN, $feeAmount);
            }

            return $lines;
        }

        $lines = [
            new LedgerPostingLine('swap_inventory_ngn', EntryDirection::Debit, AssetCode::NGN, $receivedInput),
            new LedgerPostingLine('swap_position_clearing_ngn', EntryDirection::Credit, AssetCode::NGN, $receivedInput),
            new LedgerPostingLine('swap_position_clearing_very', EntryDirection::Debit, AssetCode::VERY, $grossOutput),
            new LedgerPostingLine('swap_inventory_very', EntryDirection::Credit, AssetCode::VERY, $netOutput),
        ];

        if (bccomp($feeAmount, '0', 0) > 0) {
            $lines[] = new LedgerPostingLine('swap_fee_revenue_very', EntryDirection::Credit, AssetCode::VERY, $feeAmount);
        }

        return $lines;
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
