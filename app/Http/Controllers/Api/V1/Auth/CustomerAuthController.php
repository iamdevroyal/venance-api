<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Models\PolicyConsent;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Domains\IdentityAccess\Services\OtpService;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CustomerAuthController extends Controller
{
    public function __construct(
        private readonly OtpService $otpService,
    ) {
    }

    public function config(): JsonResponse
    {
        return response()->json([
            'otp_enabled' => $this->otpService->isEnabled(),
            'otp_provider' => $this->otpService->providerLabel(),
            'pin_length' => 6,
            'wallet_change_cooldown_hours' => SystemSetting::getInt(
                'wallet_change_cooldown_hours',
                (int) config('venance.wallet.change_cooldown_hours', 4),
            ),
        ]);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        if (! $this->otpService->isEnabled()) {
            return response()->json([
                'message' => 'SMS verification is currently disabled; you can sign in or create an account with your phone number and PIN.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'purpose' => ['required', 'string', Rule::in(['register', 'login', 'recovery'])],
        ]);

        $this->otpService->issue($validated['phone'], $validated['purpose']);

        return response()->json([
            'message' => 'Verification code dispatched if the number is eligible.',
            'expires_in_minutes' => max(1, PlatformSettingsCatalog::int('otp_ttl_minutes', (int) config('venance.auth.otp_ttl_minutes', 10))),
        ], Response::HTTP_ACCEPTED);
    }

    public function register(Request $request): JsonResponse
    {
        $otpEnabled = $this->otpService->isEnabled();

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'otp_code' => $otpEnabled ? ['required', 'digits:6'] : ['nullable', 'digits:6'],
            'pin' => ['required', 'digits:6'],
            'first_name' => ['required', 'string', 'max:80'],
            'middle_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'recovery_email' => ['nullable', 'email:rfc', 'max:255', 'unique:users,recovery_email'],
            'consents' => ['required', 'array'],
            'consents.tos_version' => ['required', 'string', 'max:32'],
            'consents.privacy_version' => ['required', 'string', 'max:32'],
            'consents.risk_disclosure_version' => ['required', 'string', 'max:32'],
        ]);

        $phone = $this->otpService->normalizeNigerianPhone($validated['phone']);

        if (User::query()->where('phone', $phone)->exists()) {
            throw ValidationException::withMessages([
                'phone' => ['An account with this phone number already exists.'],
            ]);
        }

        if ($otpEnabled) {
            $this->otpService->verify($phone, 'register', (string) $validated['otp_code']);
        }

        /** @var User $user */
        $user = DB::transaction(function () use ($validated, $phone, $request, $otpEnabled): User {
            $now = now();

            $created = User::query()->create([
                'phone' => $phone,
                'recovery_email' => $validated['recovery_email'] ?? null,
                'pin_hash' => Hash::make($validated['pin']),
                'status' => AccountStatus::Active,
                'kyc_tier' => 0,
                'phone_verified_at' => $otpEnabled ? $now : null,
            ]);

            UserProfile::query()->create([
                'user_id' => $created->id,
                'first_name' => trim($validated['first_name']),
                'middle_name' => isset($validated['middle_name']) ? trim($validated['middle_name']) : null,
                'last_name' => trim($validated['last_name']),
                'country_code' => PlatformSettingsCatalog::string('initial_market', (string) config('venance.initial_market', 'NG')),
            ]);

            $policies = [
                'tos' => $validated['consents']['tos_version'],
                'privacy' => $validated['consents']['privacy_version'],
                'risk_disclosure' => $validated['consents']['risk_disclosure_version'],
            ];

            foreach ($policies as $type => $version) {
                PolicyConsent::query()->create([
                    'user_id' => $created->id,
                    'policy_type' => $type,
                    'policy_version' => $version,
                    'accepted_at' => $now,
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            return $created;
        });

        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->formatCustomer($user->load('profile')),
        ], Response::HTTP_CREATED);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'pin' => ['required', 'digits:6'],
        ]);

        $phone = $this->otpService->normalizeNigerianPhone($validated['phone']);
        $lockKey = 'auth:pin-failures:'.sha1($phone);
        $maxAttempts = max(1, PlatformSettingsCatalog::int('pin_max_attempts', (int) config('venance.auth.pin_max_attempts', 5)));
        $decaySeconds = max(60, PlatformSettingsCatalog::int('pin_lockout_minutes', (int) config('venance.auth.pin_lockout_minutes', 15)) * 60);

        if (RateLimiter::tooManyAttempts($lockKey, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($lockKey);
            $hint = $this->otpService->isEnabled() ? ' or use OTP recovery' : '';

            return response()->json([
                'message' => "Too many failed PIN attempts. Try again in {$seconds} seconds{$hint}.",
                'retry_after_seconds' => $seconds,
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $user = User::query()->where('phone', $phone)->with('profile')->first();

        if ($user === null || ! Hash::check($validated['pin'], $user->pin_hash)) {
            RateLimiter::hit($lockKey, $decaySeconds);
            if ($user !== null && RateLimiter::attempts($lockKey) >= $maxAttempts) {
                RiskAlert::query()->create([
                    'user_id' => $user->id,
                    'alert_type' => 'customer_pin_lockout',
                    'severity' => 'high',
                    'status' => 'open',
                    'details' => ['phone_tail' => substr($phone, -4), 'ip_address' => $request->ip()],
                ]);
            }

            throw ValidationException::withMessages([
                'phone' => ['Invalid phone number or PIN.'],
            ]);
        }

        RateLimiter::clear($lockKey);

        if (! $user->status->canAuthenticate()) {
            return response()->json([
                'message' => 'Account is not permitted to sign in.',
                'account_status' => $user->status->value,
            ], Response::HTTP_FORBIDDEN);
        }

        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->formatCustomer($user),
        ]);
    }

    public function loginWithOtp(Request $request): JsonResponse
    {
        if (! $this->otpService->isEnabled()) {
            return response()->json([
                'message' => 'OTP login is currently unavailable. Please sign in with your phone number and 6-digit PIN.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'otp_code' => ['required', 'digits:6'],
            'pin' => ['required', 'digits:6'],
        ]);

        $phone = $this->otpService->normalizeNigerianPhone($validated['phone']);
        $lockKey = 'auth:pin-failures:'.sha1($phone);
        $maxAttempts = max(1, PlatformSettingsCatalog::int('pin_max_attempts', (int) config('venance.auth.pin_max_attempts', 5)));
        $decaySeconds = max(60, PlatformSettingsCatalog::int('pin_lockout_minutes', (int) config('venance.auth.pin_lockout_minutes', 15)) * 60);

        if (RateLimiter::tooManyAttempts($lockKey, $maxAttempts)) {
            return response()->json([
                'message' => 'Too many failed PIN attempts. Use OTP recovery or wait for cooldown.',
                'retry_after_seconds' => RateLimiter::availableIn($lockKey),
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $user = User::query()->where('phone', $phone)->with('profile')->first();

        if ($user === null || ! Hash::check($validated['pin'], $user->pin_hash)) {
            RateLimiter::hit($lockKey, $decaySeconds);
            throw ValidationException::withMessages(['phone' => ['Invalid phone number or PIN.']]);
        }

        RateLimiter::clear($lockKey);

        if (! $user->status->canAuthenticate()) {
            return response()->json([
                'message' => 'Account is not permitted to sign in.',
                'account_status' => $user->status->value,
            ], Response::HTTP_FORBIDDEN);
        }

        $this->otpService->verify($phone, 'login', $validated['otp_code']);

        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->formatCustomer($user),
        ]);
    }

    public function recoverPin(Request $request): JsonResponse
    {
        if (! $this->otpService->isEnabled()) {
            return response()->json([
                'message' => 'Self-service SMS PIN reset is currently unavailable while SMS verification is offline.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'otp_code' => ['required', 'digits:6'],
            'new_pin' => ['required', 'digits:6'],
            'recovery_email' => ['nullable', 'email:rfc'],
        ]);

        $phone = $this->otpService->normalizeNigerianPhone($validated['phone']);
        $user = User::query()->where('phone', $phone)->first();

        if ($user === null) {
            throw ValidationException::withMessages(['phone' => ['Account not found.']]);
        }

        if ($user->recovery_email !== null && strtolower((string) ($validated['recovery_email'] ?? '')) !== strtolower($user->recovery_email)) {
            throw ValidationException::withMessages(['recovery_email' => ['Recovery email does not match account records.']]);
        }

        $this->otpService->verify($phone, 'recovery', $validated['otp_code']);

        $cooldownHours = SystemSetting::getInt(
            'wallet_change_cooldown_hours',
            (int) config('venance.wallet.change_cooldown_hours', 4),
        );
        DB::transaction(function () use ($user, $validated, $cooldownHours): void {
            $user->pin_hash = Hash::make($validated['new_pin']);
            $user->recovery_cooldown_until = now()->addHours($cooldownHours);
            $user->save();
            $user->tokens()->delete();
        });

        return response()->json([
            'message' => 'PIN updated. Active sessions revoked and sensitive changes placed in security cooling-off period.',
            'recovery_cooldown_until' => $user->fresh()->recovery_cooldown_until?->toIso8601String(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');
        $user->load(['profile', 'consents']);

        return response()->json([
            'user' => $this->formatCustomer($user),
            'consents' => $user->consents->map(static fn (PolicyConsent $c): array => [
                'policy_type' => $c->policy_type,
                'policy_version' => $c->policy_version,
                'accepted_at' => $c->accepted_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:80'],
            'middle_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'recovery_email' => ['nullable', 'email:rfc', 'max:255', Rule::unique('users', 'recovery_email')->ignore($user->id)],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
        ]);

        DB::transaction(function () use ($user, $validated): void {
            $email = isset($validated['recovery_email']) && trim((string) $validated['recovery_email']) !== ''
                ? strtolower(trim((string) $validated['recovery_email']))
                : null;

            $user->recovery_email = $email;
            $user->save();

            $profile = $user->profile()->firstOrNew(['user_id' => $user->id]);
            $profile->first_name = trim($validated['first_name']);
            $profile->middle_name = isset($validated['middle_name']) && trim((string) $validated['middle_name']) !== ''
                ? trim((string) $validated['middle_name'])
                : null;
            $profile->last_name = trim($validated['last_name']);
            if (array_key_exists('date_of_birth', $validated)) {
                $profile->date_of_birth = $validated['date_of_birth'] ?: null;
            }
            if (! $profile->exists) {
                $profile->country_code = PlatformSettingsCatalog::string('initial_market', (string) config('venance.initial_market', 'NG'));
            }
            $profile->save();
        });

        return response()->json([
            'message' => 'Profile details updated.',
            'user' => $this->formatCustomer($user->fresh('profile')),
        ]);
    }

    public function updatePin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_pin' => ['required', 'digits:6'],
            'new_pin' => ['required', 'digits:6', 'different:current_pin'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        if (! Hash::check($validated['current_pin'], $user->pin_hash)) {
            throw ValidationException::withMessages([
                'current_pin' => ['Current 6-digit PIN is incorrect.'],
            ]);
        }

        $user->pin_hash = Hash::make($validated['new_pin']);
        $user->save();

        return response()->json([
            'message' => 'Security PIN updated successfully.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user('customer');
        $user?->currentAccessToken()?->delete();

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCustomer(User $user): array
    {
        return [
            'id' => $user->id,
            'phone' => $user->phone,
            'recovery_email' => $user->recovery_email,
            'status' => $user->status->value,
            'kyc_tier' => $user->kyc_tier,
            'phone_verified_at' => $user->phone_verified_at?->toIso8601String(),
            'profile' => $user->profile ? [
                'first_name' => $user->profile->first_name,
                'middle_name' => $user->profile->middle_name,
                'last_name' => $user->profile->last_name,
                'date_of_birth' => $user->profile->date_of_birth?->format('Y-m-d'),
                'country_code' => $user->profile->country_code,
            ] : null,
        ];
    }
}
