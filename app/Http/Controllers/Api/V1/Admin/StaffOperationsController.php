<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Models\KycCase;
use App\Domains\IdentityAccess\Models\StaffUser;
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
