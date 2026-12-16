<?php

declare(strict_types=1);

namespace App\Domains\Swaps\Services;

use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\Swaps\Contracts\LiquidityProviderInterface;
use App\Domains\Swaps\Models\LiquiditySource;
use App\Domains\Swaps\Models\SwapExecution;
use App\Domains\Swaps\Models\SwapQuote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformInventoryProvider implements LiquidityProviderInterface
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AdminAuditService $audit,
    ) {
    }

    public function getActiveSourceForAsset(string $assetCode): LiquiditySource
    {
        $source = LiquiditySource::query()
            ->where('source_type', 'platform_inventory')
            ->where('asset_code', strtoupper($assetCode))
            ->where('is_active', true)
            ->first();

        if ($source === null) {
            throw ValidationException::withMessages([
                'liquidity' => ["No active platform inventory liquidity source is configured for {$assetCode}."],
            ]);
        }

        return $source;
    }

    public function reserve(LiquiditySource $source, string $amountBaseUnits): void
    {
        $available = $this->normalizeInt((string) $source->available_balance_base_units);
        $reserved = $this->normalizeInt((string) $source->reserved_balance_base_units);

        if (bccomp($available, $amountBaseUnits, 0) < 0) {
            throw ValidationException::withMessages([
                'liquidity' => ["Insufficient {$source->asset_code} platform inventory liquidity for this swap."],
            ]);
        }

        $source->available_balance_base_units = bcsub($available, $amountBaseUnits, 0);
        $source->reserved_balance_base_units = bcadd($reserved, $amountBaseUnits, 0);
        $source->save();
    }

    public function releaseReservation(LiquiditySource $source, string $amountBaseUnits): void
    {
        $available = $this->normalizeInt((string) $source->available_balance_base_units);
        $reserved = $this->normalizeInt((string) $source->reserved_balance_base_units);

        $releaseAmount = bccomp($reserved, $amountBaseUnits, 0) >= 0 ? $amountBaseUnits : $reserved;
        if (bccomp($releaseAmount, '0', 0) <= 0) {
            return;
        }

        $source->reserved_balance_base_units = bcsub($reserved, $releaseAmount, 0);
        $source->available_balance_base_units = bcadd($available, $releaseAmount, 0);
        $source->save();
    }

    public function consumeReservationAndCreditInput(
        LiquiditySource $outputSource,
        LiquiditySource $inputSource,
        string $reservedOutputBaseUnits,
        string $receivedInputBaseUnits,
    ): void {
        $reserved = $this->normalizeInt((string) $outputSource->reserved_balance_base_units);
        if (bccomp($reserved, $reservedOutputBaseUnits, 0) < 0) {
            throw ValidationException::withMessages([
                'quote' => ['Reserved swap liquidity is no longer available for this quote.'],
            ]);
        }

        $outputSource->reserved_balance_base_units = bcsub($reserved, $reservedOutputBaseUnits, 0);
        $outputSource->save();

        $inputAvailable = $this->normalizeInt((string) $inputSource->available_balance_base_units);
        $inputSource->available_balance_base_units = bcadd($inputAvailable, $receivedInputBaseUnits, 0);
        $inputSource->save();
    }

    public function adjustInventory(
        LiquiditySource $source,
        string $operation,
        string $amountBaseUnits,
        ?int $indicativeRateKoboPerVery,
        StaffUser $staff,
        string $reason,
        string $idempotencyKey,
        ?Request $request = null,
    ): LiquiditySource {
        if (! in_array($operation, ['deposit', 'withdraw', 'set_rate'], true)) {
            throw ValidationException::withMessages([
                'operation' => ['Operation must be deposit, withdraw, or set_rate.'],
            ]);
        }

        return DB::transaction(function () use (
            $source,
            $operation,
            $amountBaseUnits,
            $indicativeRateKoboPerVery,
            $staff,
            $reason,
            $idempotencyKey,
            $request,
        ): LiquiditySource {
            /** @var LiquiditySource $locked */
            $locked = LiquiditySource::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();

            $before = [
                'available_balance_base_units' => $this->normalizeInt((string) $locked->available_balance_base_units),
                'reserved_balance_base_units' => $this->normalizeInt((string) $locked->reserved_balance_base_units),
                'indicative_rate_kobo_per_very' => $locked->indicative_rate_kobo_per_very,
            ];

            if ($indicativeRateKoboPerVery !== null) {
                if ($indicativeRateKoboPerVery <= 0) {
                    throw ValidationException::withMessages([
                        'indicative_rate_kobo_per_very' => ['Indicative swap rate must be positive.'],
                    ]);
                }
                $locked->indicative_rate_kobo_per_very = $indicativeRateKoboPerVery;
            }

            if ($operation !== 'set_rate') {
                if (! preg_match('/^\d+$/', $amountBaseUnits) || bccomp($amountBaseUnits, '0', 0) <= 0) {
                    throw ValidationException::withMessages([
                        'amount_base_units' => ['Adjustment amount must be a positive integer in base units.'],
                    ]);
                }

                $assetCode = AssetCode::from($locked->asset_code);
                $inventoryAccount = $assetCode === AssetCode::VERY ? 'swap_inventory_very' : 'swap_inventory_ngn';
                $clearingAccount = $assetCode === AssetCode::VERY ? 'swap_position_clearing_very' : 'swap_position_clearing_ngn';
                $available = $this->normalizeInt((string) $locked->available_balance_base_units);

                if ($operation === 'deposit') {
                    $locked->available_balance_base_units = bcadd($available, $amountBaseUnits, 0);
                    $lines = [
                        new LedgerPostingLine($inventoryAccount, EntryDirection::Debit, $assetCode, $amountBaseUnits),
                        new LedgerPostingLine($clearingAccount, EntryDirection::Credit, $assetCode, $amountBaseUnits),
                    ];
                } else {
                    if (bccomp($available, $amountBaseUnits, 0) < 0) {
                        throw ValidationException::withMessages([
                            'amount_base_units' => ['Cannot withdraw more than unreserved available inventory.'],
                        ]);
                    }
                    $locked->available_balance_base_units = bcsub($available, $amountBaseUnits, 0);
                    $lines = [
                        new LedgerPostingLine($clearingAccount, EntryDirection::Debit, $assetCode, $amountBaseUnits),
                        new LedgerPostingLine($inventoryAccount, EntryDirection::Credit, $assetCode, $amountBaseUnits),
                    ];
                }

                $this->ledger->postJournal(
                    idempotencyKey: "swap_inventory:{$locked->code}:{$idempotencyKey}",
                    description: "Platform swap inventory {$operation} ({$locked->asset_code}): {$reason}",
                    lines: $lines,
                    referenceType: LiquiditySource::class,
                    referenceId: (string) $locked->id,
                    postedByType: StaffUser::class,
                    postedById: (int) $staff->id,
                );
            }

            $locked->save();

            $after = [
                'available_balance_base_units' => $this->normalizeInt((string) $locked->available_balance_base_units),
                'reserved_balance_base_units' => $this->normalizeInt((string) $locked->reserved_balance_base_units),
                'indicative_rate_kobo_per_very' => $locked->indicative_rate_kobo_per_very,
            ];

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: "swaps.liquidity_{$operation}",
                targetType: LiquiditySource::class,
                targetId: $locked->id,
                reason: $reason,
                beforeState: $before,
                afterState: $after,
                request: $request,
            );

            return $locked->fresh();
        });
    }

    public function reconcileInventory(): array
    {
        $sources = LiquiditySource::query()
            ->where('source_type', 'platform_inventory')
            ->get()
            ->keyBy('asset_code');

        $accounts = LedgerAccount::query()
            ->whereIn('code', [
                'swap_inventory_very',
                'swap_inventory_ngn',
                'swap_fee_revenue_very',
                'swap_fee_revenue_ngn',
            ])
            ->get()
            ->keyBy('code');

        $results = [];
        $allMatched = true;

        foreach (['VERY' => 'swap_inventory_very', 'NGN' => 'swap_inventory_ngn'] as $asset => $ledgerCode) {
            /** @var LiquiditySource|null $source */
            $source = $sources->get($asset);
            /** @var LedgerAccount|null $account */
            $account = $accounts->get($ledgerCode);

            $available = $source ? $this->normalizeInt((string) $source->available_balance_base_units) : '0';
            $reserved = $source ? $this->normalizeInt((string) $source->reserved_balance_base_units) : '0';
            $sourceTotal = bcadd($available, $reserved, 0);
            $ledgerBalance = $account ? $this->normalizeInt((string) $account->balance_base_units) : '0';
            $delta = bcsub($ledgerBalance, $sourceTotal, 0);
            $matches = bccomp($delta, '0', 0) === 0;

            if (! $matches) {
                $allMatched = false;
            }

            $results[$asset] = [
                'source_code' => $source?->code,
                'available_base_units' => $available,
                'reserved_base_units' => $reserved,
                'source_total_base_units' => $sourceTotal,
                'ledger_account_code' => $ledgerCode,
                'ledger_balance_base_units' => $ledgerBalance,
                'delta_base_units' => $delta,
                'reconciled' => $matches,
            ];
        }

        return [
            'reconciled' => $allMatched,
            'assets' => $results,
            'fee_revenue' => [
                'VERY' => $accounts->get('swap_fee_revenue_very')
                    ? $this->normalizeInt((string) $accounts->get('swap_fee_revenue_very')->balance_base_units)
                    : '0',
                'NGN' => $accounts->get('swap_fee_revenue_ngn')
                    ? $this->normalizeInt((string) $accounts->get('swap_fee_revenue_ngn')->balance_base_units)
                    : '0',
            ],
            'checked_at' => now()->toIso8601String(),
        ];
    }

    public function buildSettlementReference(SwapQuote $quote, ?SwapExecution $execution = null): string
    {
        return 'INV-'.strtoupper(Str::random(12));
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
