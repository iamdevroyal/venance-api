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
        $query = User::query()
            ->with('profile:user_id,first_name,middle_name,last_name,country_code')
            ->orderByDesc('id');

        if ($q !== '') {
            $query->where(function ($sub) use ($q): void {
                $sub->where('phone', 'like', "%{$q}%")
                    ->orWhere('recovery_email', 'like', "%{$q}%");
            });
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
}
