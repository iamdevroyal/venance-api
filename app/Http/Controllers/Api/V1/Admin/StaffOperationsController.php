<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\Disputes\Models\Dispute;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Models\EscrowRefund;
use App\Domains\Escrow\Models\EscrowRelease;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Models\KycCase;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Services\OtpService;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StaffOperationsController extends Controller
{
    public function __construct(
        private readonly AdminAuditService $audit,
    ) {
    }

    public function overview(): JsonResponse
    {
        return response()->json([
            'emergency_pause' => SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false)),
            'swaps_enabled' => SystemSetting::getBool('swaps_enabled', (bool) config('venance.swaps.enabled', false)),
            'store_enabled' => SystemSetting::getBool('store_enabled', (bool) config('venance.store.enabled', false)),
            'earn_enabled' => SystemSetting::getBool('earn_enabled', (bool) config('venance.lending.earn_enabled', false)),
            'loans_enabled' => SystemSetting::getBool('loans_enabled', (bool) config('venance.lending.loans_enabled', false)),
            'counts' => [
                'users' => User::query()->count(),
                'pending_kyc' => KycCase::query()->where('status', 'pending')->count(),
                'escrow_exceptions' => EscrowDeposit::query()->where('status', 'exception')->count(),
                'pending_releases' => EscrowRelease::query()->whereIn('status', ['approval_required', 'pending_approval', 'pending', 'queued', 'broadcasting', 'awaiting_manual_payout'])->count(),
                'pending_refunds' => EscrowRefund::query()->whereIn('status', ['approval_required', 'pending_approval', 'pending', 'queued', 'broadcasting', 'awaiting_manual_payout'])->count(),
                'open_disputes' => Dispute::query()->whereIn('status', ['open', 'under_review', 'escalated'])->count(),
                'open_risk_alerts' => RiskAlert::query()->where('status', 'open')->count(),
            ],
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $status = trim((string) $request->query('status', ''));
        $query = User::query()
            ->with('profile:user_id,first_name,middle_name,last_name,country_code')
            ->orderByDesc('id');

        if ($q !== '') {
            $needle = '%'.mb_strtolower($q).'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->whereRaw('LOWER(phone) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(COALESCE(recovery_email, \'\')) LIKE ?', [$needle])
                    ->orWhereHas('profile', function ($p) use ($needle): void {
                        $p->whereRaw('LOWER(first_name) LIKE ?', [$needle])
                            ->orWhereRaw('LOWER(COALESCE(middle_name, \'\')) LIKE ?', [$needle])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$needle]);
                    });
            });
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        return response()->json($query->paginate(25));
    }

    public function kycCases(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $query = KycCase::query()
            ->with('user:id,phone,kyc_tier,status', 'user.profile:user_id,first_name,last_name')
            ->orderByDesc('id');

        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where('status', $status);
        }

        return response()->json($query->paginate(25));
    }

    public function riskAlerts(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $query = RiskAlert::query()->orderByDesc('id');

        if ($status !== '') {
            $query->where('status', $status);
        }

        return response()->json($query->paginate(50));
    }

    public function resolveRiskAlert(Request $request, RiskAlert $alert): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $before = ['status' => $alert->status];

        $alert->status = 'resolved';
        $alert->resolved_by_staff_id = $staff->id;
        $alert->resolved_at = now();
        $details = is_array($alert->details) ? $alert->details : [];
        $details['resolution_notes'] = trim($validated['notes']);
        $alert->details = $details;
        $alert->save();

        $this->audit->record(
            actorType: StaffUser::class,
            actorId: (int) $staff->id,
            action: 'risk_alert.resolved',
            targetType: RiskAlert::class,
            targetId: $alert->id,
            reason: $validated['notes'],
            beforeState: $before,
            afterState: ['status' => $alert->status],
            request: $request,
        );

        return response()->json(['alert' => $alert]);
    }

    public function auditLogs(): JsonResponse
    {
        $logs = AdminAuditLog::query()
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($logs);
    }

    public function updateUserStatus(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(array_map(static fn (AccountStatus $s): string => $s->value, AccountStatus::cases()))],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        $before = ['status' => $user->status->value];
        $user->status = AccountStatus::from($validated['status']);
        $user->save();

        $this->audit->record(
            actorType: StaffUser::class,
            actorId: (int) $staff->id,
            action: 'user.status_updated',
            targetType: User::class,
            targetId: $user->id,
            reason: $validated['reason'],
            beforeState: $before,
            afterState: ['status' => $user->status->value],
            request: $request,
        );

        return response()->json([
            'user_id' => $user->id,
            'status' => $user->status->value,
        ]);
    }

    public function setEmergencyPause(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'paused' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        $previous = SystemSetting::getBool('emergency_pause', false);
        $nextValue = $validated['paused'] ? 'true' : 'false';

        SystemSetting::query()->updateOrCreate(
            ['key' => 'emergency_pause'],
            [
                'value' => $nextValue,
                'value_type' => 'boolean',
                'updated_by_staff_id' => $staff->id,
            ],
        );

        $this->audit->record(
            actorType: StaffUser::class,
            actorId: (int) $staff->id,
            action: 'system.emergency_pause_updated',
            targetType: SystemSetting::class,
            targetId: 'emergency_pause',
            reason: $validated['reason'],
            beforeState: ['emergency_pause' => $previous],
            afterState: ['emergency_pause' => $validated['paused']],
            request: $request,
        );

        return response()->json([
            'emergency_pause' => $validated['paused'],
        ]);
    }

    public function reviewKyc(Request $request, KycCase $kycCase): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'notes' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        DB::transaction(function () use ($kycCase, $validated, $staff, $request): void {
            /** @var KycCase $locked */
            $locked = KycCase::query()->lockForUpdate()->findOrFail($kycCase->id);
            $before = ['status' => $locked->status];

            $locked->status = $validated['decision'];
            $locked->reviewed_by_staff_id = $staff->id;
            $locked->review_notes = $validated['notes'];
            $locked->reviewed_at = now();
            $locked->save();

            if ($validated['decision'] === 'approved') {
                /** @var User $user */
                $user = User::query()->lockForUpdate()->findOrFail($locked->user_id);
                if ($locked->target_tier > $user->kyc_tier) {
                    $user->kyc_tier = $locked->target_tier;
                    $user->save();
                }
            }

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'kyc.reviewed',
                targetType: KycCase::class,
                targetId: $locked->id,
                reason: $validated['notes'],
                beforeState: $before,
                afterState: ['status' => $locked->status, 'target_tier' => $locked->target_tier],
                request: $request,
            );
        });

        return response()->json(['kyc_case' => $kycCase->fresh()]);
    }

    public function settings(OtpService $otpService): JsonResponse
    {
        $rows = SystemSetting::query()->orderBy('key')->get()->keyBy('key');
        $defs = PlatformSettingsCatalog::definitionsByKey();

        $settings = [];
        foreach ($defs as $key => $def) {
            $row = $rows->get($key);
            $isSecret = (bool) ($def['is_secret'] ?? false);
            $defaultVal = ($def['default'])();

            if ($isSecret) {
                $effective = SystemSetting::getSecret($key, (string) $defaultVal);
                $hasValue = trim($effective) !== '';

                $settings[$key] = [
                    'key' => $key,
                    'category' => (string) $def['category'],
                    'label' => (string) $def['label'],
                    'value' => '',
                    'value_type' => (string) $def['value_type'],
                    'is_secret' => true,
                    'has_value' => $hasValue,
                    'masked_preview' => SystemSetting::maskSecret($effective),
                    'options' => $def['options'] ?? null,
                    'description' => (string) $def['description'],
                    'updated_at' => $row?->updated_at?->toIso8601String(),
                ];
            } else {
                $settings[$key] = [
                    'key' => $key,
                    'category' => (string) $def['category'],
                    'label' => (string) $def['label'],
                    'value' => $row !== null ? (string) $row->value : (string) $defaultVal,
                    'value_type' => (string) ($row?->value_type ?: $def['value_type']),
                    'is_secret' => false,
                    'has_value' => true,
                    'masked_preview' => null,
                    'options' => $def['options'] ?? null,
                    'description' => (string) ($row?->description ?: $def['description']),
                    'updated_at' => $row?->updated_at?->toIso8601String(),
                ];
            }
        }

        // Preserve any custom/extra DB settings not in catalog under 'custom'.
        foreach ($rows as $row) {
            if (isset($settings[$row->key])) {
                continue;
            }
            $settings[$row->key] = [
                'key' => $row->key,
                'category' => 'custom',
                'label' => $row->key,
                'value' => (string) $row->value,
                'value_type' => (string) $row->value_type,
                'is_secret' => false,
                'has_value' => true,
                'masked_preview' => null,
                'options' => null,
                'description' => $row->description,
                'updated_at' => $row->updated_at?->toIso8601String(),
            ];
        }

        $escrowAddress = PlatformSettingsCatalog::activeEscrowAddress();
        $earnAddress = PlatformSettingsCatalog::earnPoolAddress();
        $vaultAddress = PlatformSettingsCatalog::collateralVaultAddress();

        return response()->json([
            'settings' => array_values($settings),
            'runtime' => [
                'app_env' => (string) config('app.env'),
                'otp_driver' => PlatformSettingsCatalog::string('otp_driver', (string) config('venance.auth.otp_driver', 'log')),
                'otp_enabled' => $otpService->isEnabled(),
                'termii_configured' => trim(PlatformSettingsCatalog::secret('termii_api_key', (string) config('venance.auth.termii.api_key', ''))) !== '',
                'bank_resolver_driver' => PlatformSettingsCatalog::string('payment_bank_resolver_driver', (string) config('venance.payment.bank_resolver_driver', 'local')),
                'payment_gateway_driver' => PlatformSettingsCatalog::string('payment_gateway_driver', (string) config('venance.payment.gateway_driver', 'sandbox')),
                'paystack_configured' => trim(PlatformSettingsCatalog::secret('paystack_secret_key', (string) config('venance.payment.paystack_secret_key', ''))) !== '',
                'store_provider_driver' => PlatformSettingsCatalog::string('store_provider_driver', (string) config('venance.store.provider_driver', 'sandbox')),
                'verychain_chain_id' => PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613)),
                'escrow_signer_mode' => PlatformSettingsCatalog::signerMode(false),
                'escrow_shared_address' => $escrowAddress,
                'earn_pool_address' => $earnAddress,
                'collateral_vault_address' => $vaultAddress,
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'settings' => ['required', 'array', 'min:1'],
            'settings.*.key' => ['required', 'string', 'max:128', 'regex:/^[a-z0-9_]+$/'],
            'settings.*.value' => ['present', 'nullable', 'string', 'max:1000'],
            'settings.*.value_type' => ['sometimes', 'string', Rule::in(['boolean', 'integer', 'string'])],
            'settings.*.description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'settings.*.clear_secret' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $defs = PlatformSettingsCatalog::definitionsByKey();

        $updated = DB::transaction(function () use ($validated, $staff, $request, $defs): array {
            $before = [];
            $after = [];
            $pendingCustody = [];
            $urlKeys = [
                'verychain_rpc_url',
                'verychain_fallback_rpc_url',
                'verychain_veryscan_base_url',
                'termii_base_url',
                'paystack_base_url',
                'store_vtpass_base_url',
                'store_reloadly_base_url',
            ];

            foreach ($validated['settings'] as $item) {
                $key = $item['key'];
                $def = $defs[$key] ?? null;
                $existing = SystemSetting::query()->where('key', $key)->first();
                $isSecret = (bool) ($def['is_secret'] ?? false);
                $type = $item['value_type'] ?? ($existing?->value_type ?? ($def['value_type'] ?? 'string'));
                $rawValue = trim((string) ($item['value'] ?? ''));

                if ($isSecret) {
                    $clearSecret = (bool) ($item['clear_secret'] ?? false);
                    if ($rawValue === '' && ! $clearSecret) {
                        continue;
                    }

                    $stored = $clearSecret ? '' : SystemSetting::encryptSecretValue($rawValue);
                    $before[$key] = $existing && trim((string) $existing->value) !== '' ? '[REDACTED]' : null;
                    $after[$key] = $clearSecret ? '[CLEARED]' : '[REDACTED]';

                    SystemSetting::query()->updateOrCreate(
                        ['key' => $key],
                        [
                            'value' => $stored,
                            'value_type' => 'string',
                            'description' => $item['description'] ?? ($existing?->description ?? ($def['description'] ?? null)),
                            'updated_by_staff_id' => $staff->id,
                        ],
                    );

                    continue;
                }

                if ($type === 'boolean') {
                    $rawValue = filter_var($rawValue, FILTER_VALIDATE_BOOL) ? 'true' : 'false';
                } elseif ($type === 'integer') {
                    if (! preg_match('/^-?\d+$/', $rawValue)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "settings.{$key}" => ["Setting {$key} must be an integer."],
                        ]);
                    }
                    $rawValue = (string) ((int) $rawValue);
                }

                if ($def !== null && isset($def['options']) && is_array($def['options'])) {
                    $rawLower = strtolower($rawValue);
                    if (! in_array($rawLower, $def['options'], true)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "settings.{$key}" => ["Setting {$key} must be one of: ".implode(', ', $def['options']).'.'],
                        ]);
                    }
                    $rawValue = $rawLower;
                }

                if (in_array($key, $urlKeys, true) && $rawValue !== '' && filter_var($rawValue, FILTER_VALIDATE_URL) === false) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "settings.{$key}" => ["Setting {$key} must be a valid URL."],
                    ]);
                }

                if (in_array($key, ['escrow_shared_address', 'earn_pool_address', 'collateral_vault_address'], true)) {
                    $rawValue = strtolower($rawValue);
                }

                if (in_array($key, ['escrow_shared_address', 'escrow_max_liability_wei', 'escrow_high_value_threshold_wei', 'earn_pool_address', 'collateral_vault_address'], true)) {
                    $pendingCustody[$key] = $rawValue;
                }

                $before[$key] = $existing?->value;
                $after[$key] = $rawValue;

                SystemSetting::query()->updateOrCreate(
                    ['key' => $key],
                    [
                        'value' => $rawValue,
                        'value_type' => $type,
                        'description' => $item['description'] ?? ($existing?->description ?? ($def['description'] ?? null)),
                        'updated_by_staff_id' => $staff->id,
                    ],
                );
            }

            if ($pendingCustody !== []) {
                PlatformSettingsCatalog::validateAndSyncCustody($pendingCustody);
            }

            $targetSummary = count($after) === 1
                ? (string) array_key_first($after)
                : substr('batch('.count($after).'):'.implode(',', array_keys($after)), 0, 64);

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'system.settings_updated',
                targetType: SystemSetting::class,
                targetId: $targetSummary,
                reason: $validated['reason'],
                beforeState: $before,
                afterState: $after,
                request: $request,
            );

            return $after;
        });

        return response()->json([
            'message' => 'System settings updated.',
            'updated' => $updated,
        ]);
    }
}
