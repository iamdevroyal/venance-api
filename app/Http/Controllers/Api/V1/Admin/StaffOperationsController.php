<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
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
                'pending_releases' => EscrowRelease::query()->whereIn('status', ['pending_approval', 'queued'])->count(),
                'pending_refunds' => EscrowRefund::query()->whereIn('status', ['pending_approval', 'queued'])->count(),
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

        $extraDefaults = [
            'otp_enabled' => [
                'key' => 'otp_enabled',
                'value' => $otpService->isEnabled() ? 'true' : 'false',
                'value_type' => 'boolean',
                'description' => 'Require SMS OTP verification for customer registration, OTP login, and PIN recovery.',
            ],
            'wallet_change_cooldown_hours' => [
                'key' => 'wallet_change_cooldown_hours',
                'value' => (string) SystemSetting::getInt(
                    'wallet_change_cooldown_hours',
                    (int) config('venance.wallet.change_cooldown_hours', 4),
                ),
                'value_type' => 'integer',
                'description' => 'Cooling-off window in hours after wallet disconnect/change or PIN recovery.',
            ],
        ];

        $settings = [];
        foreach ($rows as $row) {
            $settings[$row->key] = [
                'key' => $row->key,
                'value' => (string) $row->value,
                'value_type' => (string) $row->value_type,
                'description' => $row->description,
                'updated_at' => $row->updated_at?->toIso8601String(),
            ];
        }

        foreach ($extraDefaults as $key => $fallback) {
            if (! isset($settings[$key])) {
                $settings[$key] = $fallback + ['updated_at' => null];
            }
        }

        ksort($settings);

        return response()->json([
            'settings' => array_values($settings),
            'runtime' => [
                'app_env' => (string) config('app.env'),
                'otp_driver' => (string) config('venance.auth.otp_driver', 'log'),
                'otp_enabled' => $otpService->isEnabled(),
                'termii_configured' => trim((string) config('venance.auth.termii.api_key', '')) !== '',
                'bank_resolver_driver' => (string) config('venance.payment.bank_resolver_driver', 'local'),
                'payment_gateway_driver' => (string) config('venance.payment.gateway_driver', 'sandbox'),
                'paystack_configured' => trim((string) config('venance.payment.paystack_secret_key', '')) !== '',
                'verychain_chain_id' => (int) config('verychain.chain_id', 4613),
                'escrow_shared_address' => (string) config('venance.escrow.shared_address'),
                'earn_pool_address' => (string) config('venance.lending.earn_pool_address'),
                'collateral_vault_address' => (string) config('venance.lending.collateral_vault_address'),
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'settings' => ['required', 'array', 'min:1'],
            'settings.*.key' => ['required', 'string', 'max:128', 'regex:/^[a-z0-9_]+$/'],
            'settings.*.value' => ['required', 'string', 'max:255'],
            'settings.*.value_type' => ['sometimes', 'string', Rule::in(['boolean', 'integer', 'string'])],
            'settings.*.description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        $updated = DB::transaction(function () use ($validated, $staff, $request): array {
            $before = [];
            $after = [];

            foreach ($validated['settings'] as $item) {
                $key = $item['key'];
                $existing = SystemSetting::query()->where('key', $key)->first();
                $type = $item['value_type'] ?? ($existing?->value_type ?? 'string');
                $rawValue = trim($item['value']);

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

                $before[$key] = $existing?->value;
                $after[$key] = $rawValue;

                SystemSetting::query()->updateOrCreate(
                    ['key' => $key],
                    [
                        'value' => $rawValue,
                        'value_type' => $type,
                        'description' => $item['description'] ?? $existing?->description,
                        'updated_by_staff_id' => $staff->id,
                    ],
                );
            }

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'system.settings_updated',
                targetType: SystemSetting::class,
                targetId: implode(',', array_keys($after)),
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
