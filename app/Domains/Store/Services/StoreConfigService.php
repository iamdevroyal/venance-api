<?php

declare(strict_types=1);

namespace App\Domains\Store\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\IdentityAccess\Models\StaffUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreConfigService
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
            'enabled' => SystemSetting::getBool('store_enabled', (bool) config('venance.store.enabled', false)),
            'fee_bps' => $this->getInt('store_fee_bps', (int) config('venance.store.fee_bps', 150)),
            'min_kyc_tier' => $this->getInt('store_min_kyc_tier', (int) config('venance.store.min_kyc_tier', 1)),
            'payment_ttl_minutes' => $this->getInt('store_payment_ttl_minutes', (int) config('venance.store.payment_ttl_minutes', 15)),
            'max_order_kobo' => $this->getInt('store_max_order_kobo', (int) config('venance.store.max_order_kobo', 10000000)),
            'provider_driver' => PlatformSettingsCatalog::string('store_provider_driver', (string) config('venance.store.provider_driver', 'sandbox')),
            'supported_payment_methods' => ['very_escrow', 'ngn'],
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

        $mapping = [
            'enabled' => ['key' => 'store_enabled', 'type' => 'boolean'],
            'fee_bps' => ['key' => 'store_fee_bps', 'type' => 'integer'],
            'min_kyc_tier' => ['key' => 'store_min_kyc_tier', 'type' => 'integer'],
            'payment_ttl_minutes' => ['key' => 'store_payment_ttl_minutes', 'type' => 'integer'],
            'max_order_kobo' => ['key' => 'store_max_order_kobo', 'type' => 'integer'],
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

            $after = $this->current();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'store.config_updated',
                targetType: SystemSetting::class,
                targetId: 'store',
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
