<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\IdentityAccess\Models\StaffUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LendingConfigService
{
    public function __construct(
        private readonly AdminAuditService $audit,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function current(): array
    {
        $earnAddress = PlatformSettingsCatalog::earnPoolAddress();
        $vaultAddress = PlatformSettingsCatalog::collateralVaultAddress();
        $p2pEscrowAddress = PlatformSettingsCatalog::activeEscrowAddress();

        return [
            'earn_enabled' => SystemSetting::getBool('earn_enabled', (bool) config('venance.lending.earn_enabled', false)),
            'loans_enabled' => SystemSetting::getBool('loans_enabled', (bool) config('venance.lending.loans_enabled', false)),
            'min_kyc_tier' => $this->getInt('lending_min_kyc_tier', (int) config('venance.lending.min_kyc_tier', 1)),
            'initial_ltv_bps' => $this->getInt('loans_initial_ltv_bps', (int) config('venance.lending.initial_ltv_bps', 5000)),
            'margin_call_ltv_bps' => $this->getInt('loans_margin_call_ltv_bps', (int) config('venance.lending.margin_call_ltv_bps', 6500)),
            'liquidation_ltv_bps' => $this->getInt('loans_liquidation_ltv_bps', (int) config('venance.lending.liquidation_ltv_bps', 7500)),
            'base_apr_bps' => $this->getInt('loans_base_apr_bps', (int) config('venance.lending.base_apr_bps', 1800)),
            'origination_fee_bps' => $this->getInt('loans_origination_fee_bps', (int) config('venance.lending.origination_fee_bps', 100)),
            'liquidation_penalty_bps' => $this->getInt('loans_liquidation_penalty_bps', (int) config('venance.lending.liquidation_penalty_bps', 500)),
            'cure_period_hours' => $this->getInt('loans_cure_period_hours', (int) config('venance.lending.cure_period_hours', 24)),
            'stale_price_ttl_minutes' => $this->getInt('loans_stale_price_ttl_minutes', (int) config('venance.lending.stale_price_ttl_minutes', 30)),
            'earn_platform_fee_bps' => $this->getInt('earn_platform_fee_bps', (int) config('venance.lending.earn_platform_fee_bps', 1000)),
            'min_loan_ngn_kobo' => $this->getInt('loans_min_ngn_kobo', (int) config('venance.lending.min_loan_ngn_kobo', 500000)),
            'max_loan_ngn_kobo' => $this->getInt('loans_max_ngn_kobo', (int) config('venance.lending.max_loan_ngn_kobo', 500000000)),
            'fallback_rate_kobo_per_very' => $this->getInt('loans_fallback_rate_kobo_per_very', (int) config('venance.lending.fallback_rate_kobo_per_very', 0)),
            'custody_segregation' => [
                'p2p_escrow_address' => $p2pEscrowAddress,
                'earn_pool_address' => $earnAddress,
                'collateral_vault_address' => $vaultAddress,
                'strictly_segregated' => $earnAddress !== $p2pEscrowAddress
                    && $vaultAddress !== $p2pEscrowAddress
                    && $earnAddress !== $vaultAddress,
            ],
        ];
    }

    public function assertSegregatedCustody(): void
    {
        $cfg = $this->current()['custody_segregation'];
        if (! $cfg['strictly_segregated']) {
            throw ValidationException::withMessages([
                'custody' => ['Earn pool and collateral vault wallet addresses MUST be strictly segregated from P2P shared escrow.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $updates
     * @return array<string, mixed>
     */
    public function updateSettings(
        array $updates,
        StaffUser $staff,
        string $reason,
        ?Request $request = null,
    ): array {
        $before = $this->current();

        $nextInitial = (int) ($updates['initial_ltv_bps'] ?? $before['initial_ltv_bps']);
        $nextMargin = (int) ($updates['margin_call_ltv_bps'] ?? $before['margin_call_ltv_bps']);
        $nextLiq = (int) ($updates['liquidation_ltv_bps'] ?? $before['liquidation_ltv_bps']);

        if (! ($nextInitial < $nextMargin && $nextMargin < $nextLiq && $nextLiq <= 9000)) {
            throw ValidationException::withMessages([
                'initial_ltv_bps' => ['LTV thresholds must strictly satisfy initial_ltv < margin_call_ltv < liquidation_ltv <= 9000 bps.'],
            ]);
        }

        $nextMinLoan = (int) ($updates['min_loan_ngn_kobo'] ?? $before['min_loan_ngn_kobo']);
        $nextMaxLoan = (int) ($updates['max_loan_ngn_kobo'] ?? $before['max_loan_ngn_kobo']);
        if ($nextMinLoan <= 0 || $nextMaxLoan < $nextMinLoan) {
            throw ValidationException::withMessages([
                'min_loan_ngn_kobo' => ['Loan limits must satisfy 0 < min_loan_ngn_kobo <= max_loan_ngn_kobo.'],
            ]);
        }

        $mapping = [
            'earn_enabled' => ['key' => 'earn_enabled', 'type' => 'boolean'],
            'loans_enabled' => ['key' => 'loans_enabled', 'type' => 'boolean'],
            'min_kyc_tier' => ['key' => 'lending_min_kyc_tier', 'type' => 'integer'],
            'initial_ltv_bps' => ['key' => 'loans_initial_ltv_bps', 'type' => 'integer'],
            'margin_call_ltv_bps' => ['key' => 'loans_margin_call_ltv_bps', 'type' => 'integer'],
            'liquidation_ltv_bps' => ['key' => 'loans_liquidation_ltv_bps', 'type' => 'integer'],
            'base_apr_bps' => ['key' => 'loans_base_apr_bps', 'type' => 'integer'],
            'origination_fee_bps' => ['key' => 'loans_origination_fee_bps', 'type' => 'integer'],
            'liquidation_penalty_bps' => ['key' => 'loans_liquidation_penalty_bps', 'type' => 'integer'],
            'cure_period_hours' => ['key' => 'loans_cure_period_hours', 'type' => 'integer'],
            'stale_price_ttl_minutes' => ['key' => 'loans_stale_price_ttl_minutes', 'type' => 'integer'],
            'earn_platform_fee_bps' => ['key' => 'earn_platform_fee_bps', 'type' => 'integer'],
            'min_loan_ngn_kobo' => ['key' => 'loans_min_ngn_kobo', 'type' => 'integer'],
            'max_loan_ngn_kobo' => ['key' => 'loans_max_ngn_kobo', 'type' => 'integer'],
            'fallback_rate_kobo_per_very' => ['key' => 'loans_fallback_rate_kobo_per_very', 'type' => 'integer'],
        ];

        return DB::transaction(function () use ($updates, $mapping, $staff, $reason, $request, $before): array {
            foreach ($mapping as $inputKey => $meta) {
                if (! array_key_exists($inputKey, $updates)) {
                    continue;
                }

                $raw = $updates[$inputKey];
                $stored = $meta['type'] === 'boolean'
                    ? (((bool) $raw) ? 'true' : 'false')
                    : (string) $raw;

                SystemSetting::query()->updateOrCreate(
                    ['key' => $meta['key']],
                    [
                        'value' => $stored,
                        'value_type' => $meta['type'],
                        'updated_by_staff_id' => $staff->id,
                    ],
                );
            }

            if (array_key_exists('earn_platform_fee_bps', $updates)) {
                \App\Domains\EarnLending\Models\LendingPool::query()->update([
                    'platform_fee_bps' => (int) $updates['earn_platform_fee_bps'],
                ]);
            }

            $after = $this->current();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'lending.config_updated',
                targetType: SystemSetting::class,
                targetId: 'lending',
                reason: $reason,
                beforeState: $before,
                afterState: $after,
                request: $request,
            );

            return $after;
        });
    }

    private function getInt(string $key, int $default): int
    {
        $row = SystemSetting::query()->where('key', $key)->first();
        if ($row === null || $row->value === null || ! is_numeric($row->value)) {
            return $default;
        }

        return (int) $row->value;
    }
}
