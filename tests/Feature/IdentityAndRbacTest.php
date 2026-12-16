<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Services\OtpService;
use App\Domains\IdentityAccess\Services\TotpService;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class IdentityAndRbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_registration_with_otp_pin_and_consents(): void
    {
        $this->seed(DatabaseSeeder::class);

        $otp = app(OtpService::class)->issue('08012345678', 'register');

        $response = $this->postJson('/api/v1/auth/register', [
            'phone' => '08012345678',
            'otp_code' => $otp,
            'pin' => '482910',
            'first_name' => 'Chidi',
            'last_name' => 'Okafor',
            'consents' => [
                'tos_version' => '2026.12.1',
                'privacy_version' => '2026.12.1',
                'risk_disclosure_version' => '2026.12.1',
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('user.phone', '+2348012345678')
            ->assertJsonPath('user.status', 'active')
            ->assertJsonPath('user.kyc_tier', 0);

        $token = $response->json('token');

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('user.profile.first_name', 'Chidi')
            ->assertJsonCount(3, 'consents');

        // Customer token must never access admin staff endpoints.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->getJson('/api/v1/admin/audit-logs')
            ->assertUnauthorized();
    }

    public function test_restricted_and_suspended_customers_cannot_bypass_controls(): void
    {
        $this->seed(DatabaseSeeder::class);

        $restricted = User::query()->create([
            'phone' => '+2348020000001',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Restricted,
            'kyc_tier' => 1,
            'phone_verified_at' => now(),
        ]);

        $token = $restricted->createToken('customer-api', ['customer'])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/wallets', [
                'address' => '0x1111111111111111111111111111111111111111',
            ])
            ->assertForbidden()
            ->assertJsonPath('account_status', 'restricted');

        $suspended = User::query()->create([
            'phone' => '+2348020000002',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Suspended,
            'kyc_tier' => 1,
            'phone_verified_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'phone' => '+2348020000002',
            'pin' => '123456',
        ])->assertForbidden();
    }

    public function test_staff_mfa_rbac_and_immutable_audit_logging(): void
    {
        $this->seed(DatabaseSeeder::class);
        $secret = 'JBSWY3DPEHPK3PXP';

        $support = StaffUser::query()->create([
            'name' => 'Support One',
            'email' => 'support@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::SupportAgent,
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
            'is_active' => true,
        ]);

        $risk = StaffUser::query()->create([
            'name' => 'Risk Lead',
            'email' => 'risk@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::RiskOfficer,
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
            'is_active' => true,
        ]);

        // Missing/wrong TOTP must fail.
        $this->postJson('/api/v1/admin/auth/login', [
            'email' => 'risk@venance.ng',
            'password' => 'StrongPass!123',
            'totp_code' => '000000',
        ])->assertUnprocessable();

        $validCode = app(TotpService::class)->generateCode($secret);

        $supportToken = $this->postJson('/api/v1/admin/auth/login', [
            'email' => 'support@venance.ng',
            'password' => 'StrongPass!123',
            'totp_code' => $validCode,
        ])->assertOk()->json('token');

        $riskToken = $this->postJson('/api/v1/admin/auth/login', [
            'email' => 'risk@venance.ng',
            'password' => 'StrongPass!123',
            'totp_code' => $validCode,
        ])->assertOk()->json('token');

        // Support agent lacks permission to toggle emergency pause.
        $this->withToken($supportToken)
            ->postJson('/api/v1/admin/system/emergency-pause', [
                'paused' => true,
                'reason' => 'Testing unauthorized toggle',
            ])
            ->assertForbidden();

        // Risk officer can toggle emergency pause and an audit log is created.
        $this->app['auth']->forgetGuards();
        $this->withToken($riskToken)
            ->postJson('/api/v1/admin/system/emergency-pause', [
                'paused' => true,
                'reason' => 'VeryChain node lag detected',
            ])
            ->assertOk()
            ->assertJsonPath('emergency_pause', true);

        $this->assertTrue(SystemSetting::getBool('emergency_pause'));
        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $risk->id,
            'action' => 'system.emergency_pause_updated',
            'reason' => 'VeryChain node lag detected',
        ]);
        $this->assertGreaterThan(0, AdminAuditLog::query()->count());
        $this->assertSame($support->role, StaffRole::SupportAgent);
    }
}
