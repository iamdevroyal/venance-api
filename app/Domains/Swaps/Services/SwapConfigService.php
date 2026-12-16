<?php

declare(strict_types=1);

namespace App\Domains\Swaps\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\IdentityAccess\Models\StaffUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SwapConfigService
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
        return [
            'enabled' => SystemSetting::getBool('swaps_enabled', (bool) config('venance.swaps.enabled', false)),
            'quote_ttl_seconds' => $this->getInt('swaps_quote_ttl_seconds', (int) config('venance.swaps.quote_ttl_seconds', 30)),
            'fee_bps' => $this->getInt('swaps_fee_bps', (int) config('venance.swaps.fee_bps', 50)),
            'min_kyc_tier' => $this->getInt('swaps_min_kyc_tier', (int) config('venance.swaps.min_kyc_tier', 1)),
            'min_very_wei' => $this->getDecimalString('swaps_min_very_wei', (string) config('venance.swaps.min_very_wei', '1000000000000000000')),
            'max_very_wei' => $this->getDecimalString('swaps_max_very_wei', (string) config('venance.swaps.max_very_wei', '5000000000000000000000')),
            'max_deviation_bps' => $this->getInt('swaps_max_deviation_bps', (int) config('venance.swaps.max_deviation_bps', 500)),
            'supported_pairs' => ['VERY/NGN', 'NGN/VERY'],
            'liquidity_model' => 'platform_inventory',
        ];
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

        $nextMinWei = isset($updates['min_very_wei']) ? (string) $updates['min_very_wei'] : (string) $before['min_very_wei'];
        $nextMaxWei = isset($updates['max_very_wei']) ? (string) $updates['max_very_wei'] : (string) $before['max_very_wei'];
        if (bccomp($nextMinWei, $nextMaxWei, 0) > 0) {
            throw ValidationException::withMessages([
                'min_very_wei' => ['min_very_wei cannot exceed max_very_wei.'],
            ]);
        }

        $mapping = [
            'enabled' => ['key' => 'swaps_enabled', 'type' => 'boolean'],
            'quote_ttl_seconds' => ['key' => 'swaps_quote_ttl_seconds', 'type' => 'integer'],
            'fee_bps' => ['key' => 'swaps_fee_bps', 'type' => 'integer'],
            'min_kyc_tier' => ['key' => 'swaps_min_kyc_tier', 'type' => 'integer'],
            'min_very_wei' => ['key' => 'swaps_min_very_wei', 'type' => 'string'],
            'max_very_wei' => ['key' => 'swaps_max_very_wei', 'type' => 'string'],
            'max_deviation_bps' => ['key' => 'swaps_max_deviation_bps', 'type' => 'integer'],
        ];

        $after = DB::transaction(function () use ($updates, $mapping, $staff, $reason, $request, $before): array {
            foreach ($mapping as $inputKey => $meta) {
                if (! array_key_exists($inputKey, $updates)) {
                    continue;
                }

                $raw = $updates[$inputKey];
                $storedValue = $meta['type'] === 'boolean'
                    ? (((bool) $raw) ? 'true' : 'false')
                    : (string) $raw;

                SystemSetting::query()->updateOrCreate(
                    ['key' => $meta['key']],
                    [
                        'value' => $storedValue,
                        'value_type' => $meta['type'],
                        'updated_by_staff_id' => $staff->id,
                    ],
                );
            }

            $after = $this->current();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'swaps.config_updated',
                targetType: SystemSetting::class,
                targetId: 'swaps',
                reason: $reason,
                beforeState: $before,
                afterState: $after,
                request: $request,
            );

            return $after;
        });

        return $after;
    }

    private function getInt(string $key, int $default): int
    {
        $row = SystemSetting::query()->where('key', $key)->first();
        if ($row === null || $row->value === null || ! is_numeric($row->value)) {
            return $default;
        }

        return (int) $row->value;
    }

    private function getDecimalString(string $key, string $default): string
    {
        $row = SystemSetting::query()->where('key', $key)->first();
        if ($row === null || $row->value === null || ! preg_match('/^\d+$/', trim($row->value))) {
            return $default;
        }

        return trim($row->value);
    }
}
