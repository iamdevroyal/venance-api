<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\IdentityAccess\Contracts\SmsTransportInterface;
use App\Domains\IdentityAccess\Models\OtpChallenge;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class OtpService
{
    public const int MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly SmsTransportInterface $sms,
    ) {
    }

    public function isEnabled(): bool
    {
        $driver = strtolower(PlatformSettingsCatalog::string('otp_driver', (string) config('venance.auth.otp_driver', 'log')));

        if ($driver === 'termii') {
            $explicit = config('venance.auth.otp_enabled');
            if ($explicit === false) {
                return false;
            }

            $dbOverride = SystemSetting::findValue('otp_enabled');
            if ($dbOverride !== null && ! filter_var($dbOverride, FILTER_VALIDATE_BOOL)) {
                return false;
            }

            return trim(PlatformSettingsCatalog::secret('termii_api_key', (string) config('venance.auth.termii.api_key', ''))) !== '';
        }

        $explicit = config('venance.auth.otp_enabled');
        if ($explicit !== null) {
            return (bool) $explicit;
        }

        $dbOverride = SystemSetting::findValue('otp_enabled');
        if ($dbOverride !== null) {
            return filter_var($dbOverride, FILTER_VALIDATE_BOOL);
        }

        return app()->runningUnitTests();
    }

    public function providerLabel(): string
    {
        if (! $this->isEnabled()) {
            return 'none';
        }

        return strtolower(PlatformSettingsCatalog::string('otp_driver', (string) config('venance.auth.otp_driver', 'log')));
    }

    public function issue(string $phone, string $purpose): string
    {
        $normalizedPhone = $this->normalizeNigerianPhone($phone);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $ttl = max(1, PlatformSettingsCatalog::int('otp_ttl_minutes', (int) config('venance.auth.otp_ttl_minutes', 10)));

        OtpChallenge::query()->create([
            'phone' => $normalizedPhone,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes($ttl),
        ]);

        $this->sms->send(
            $normalizedPhone,
            "Your Venance {$purpose} verification code is {$code}. Valid for {$ttl} minutes. Never share this code.",
        );

        return $code;
    }

    public function verify(string $phone, string $purpose, string $code): void
    {
        $normalizedPhone = $this->normalizeNigerianPhone($phone);

        $challenge = OtpChallenge::query()
            ->where('phone', $normalizedPhone)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        if ($challenge === null || $challenge->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'otp_code' => ['OTP challenge is missing or expired. Request a new code.'],
            ]);
        }

        if ($challenge->attempts >= self::MAX_ATTEMPTS) {
            throw ValidationException::withMessages([
                'otp_code' => ['Maximum OTP verification attempts exceeded. Request a new code.'],
            ]);
        }

        $challenge->attempts++;
        $challenge->save();

        if (! Hash::check(trim($code), $challenge->code_hash)) {
            throw ValidationException::withMessages([
                'otp_code' => ['Invalid OTP code.'],
            ]);
        }

        $challenge->consumed_at = now();
        $challenge->save();
    }

    public function normalizeNigerianPhone(string $raw): string
    {
        $clean = preg_replace('/[\s\-()]/', '', trim($raw)) ?? '';
        if (preg_match('/^0([789][01]\d{8})$/', $clean, $m)) {
            return '+234'.$m[1];
        }
        if (preg_match('/^234([789][01]\d{8})$/', $clean, $m)) {
            return '+234'.$m[1];
        }
        if (preg_match('/^\+234([789][01]\d{8})$/', $clean)) {
            return $clean;
        }

        throw ValidationException::withMessages([
            'phone' => ['Provide a valid Nigerian mobile phone number (e.g. +2348012345678 or 08012345678).'],
        ]);
    }
}
