<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Services\TotpService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class StaffAuthController extends Controller
{
    public function __construct(
        private readonly TotpService $totp,
        private readonly AdminAuditService $audit,
    ) {
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc'],
            'password' => ['required', 'string'],
            'totp_code' => ['nullable', 'digits:6'],
        ]);

        $staff = StaffUser::query()
            ->where('email', strtolower(trim($validated['email'])))
            ->first();

        if ($staff === null || ! Hash::check($validated['password'], $staff->password)) {
            throw ValidationException::withMessages([
                'email' => ['Invalid staff credentials.'],
            ]);
        }

        if (! $staff->is_active) {
            return response()->json(['message' => 'Staff account is disabled.'], Response::HTTP_FORBIDDEN);
        }

        if ($staff->totp_enabled_at === null && app()->environment('production')) {
            return response()->json([
                'message' => 'Staff MFA must be enrolled before signing in to production.',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($staff->totp_enabled_at !== null && $staff->totp_secret !== null) {
            $code = (string) ($validated['totp_code'] ?? '');
            if (! $this->totp->verifyCode($staff->totp_secret, $code)) {
                throw ValidationException::withMessages([
                    'totp_code' => ['Valid 6-digit MFA code is required.'],
                ]);
            }
        }

        $staff->last_login_at = now();
        $staff->save();

        $this->audit->record(
            actorType: StaffUser::class,
            actorId: (int) $staff->id,
            action: 'staff.login',
            targetType: StaffUser::class,
            targetId: $staff->id,
            request: $request,
        );

        $token = $staff->createToken('staff-api', ['staff', "role:{$staff->role->value}"])->plainTextToken;

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'staff' => [
                'id' => $staff->id,
                'name' => $staff->name,
                'email' => $staff->email,
                'role' => $staff->role->value,
                'mfa_enabled' => $staff->totp_enabled_at !== null,
            ],
        ]);
    }

    public function setupMfa(Request $request): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        if ($staff->totp_enabled_at !== null) {
            throw ValidationException::withMessages([
                'mfa' => ['TOTP MFA is already enabled on this staff account.'],
            ]);
        }

        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= $alphabet[random_int(0, 31)];
        }

        $staff->totp_secret = $secret;
        $staff->save();

        $issuer = rawurlencode('Venance Admin');
        $account = rawurlencode($staff->email);

        return response()->json([
            'secret' => $secret,
            'otpauth_uri' => "otpauth://totp/{$issuer}:{$account}?secret={$secret}&issuer={$issuer}&digits=6&period=30",
        ]);
    }

    public function confirmMfa(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'totp_code' => ['required', 'digits:6'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        if ($staff->totp_secret === null || ! $this->totp->verifyCode($staff->totp_secret, $validated['totp_code'])) {
            throw ValidationException::withMessages([
                'totp_code' => ['Invalid 6-digit authenticator verification code.'],
            ]);
        }

        $staff->totp_enabled_at = now();
        $staff->save();

        $this->audit->record(
            actorType: StaffUser::class,
            actorId: (int) $staff->id,
            action: 'staff.mfa_enabled',
            targetType: StaffUser::class,
            targetId: $staff->id,
            request: $request,
        );

        return response()->json([
            'mfa_enabled' => true,
            'totp_enabled_at' => $staff->totp_enabled_at->toIso8601String(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        return response()->json([
            'staff' => [
                'id' => $staff->id,
                'name' => $staff->name,
                'email' => $staff->email,
                'role' => $staff->role->value,
                'mfa_enabled' => $staff->totp_enabled_at !== null,
                'last_login_at' => $staff->last_login_at?->toIso8601String(),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $staff = $request->user('staff');
        $staff?->currentAccessToken()?->delete();

        return response()->json([], Response::HTTP_NO_CONTENT);
    }
}
