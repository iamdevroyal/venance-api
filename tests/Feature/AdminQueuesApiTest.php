<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminQueuesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_queue_and_me_endpoints_enforce_staff_guard_and_rbac(): void
    {
        $this->seed(DatabaseSeeder::class);

        $super = StaffUser::query()->create([
            'name' => 'Super Ops',
            'email' => 'ops-super@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::SuperAdmin,
            'is_active' => true,
        ]);

        $support = StaffUser::query()->create([
            'name' => 'Support Agent',
            'email' => 'ops-support@venance.ng',
            'password' => 'StrongPass!123',
            'role' => StaffRole::SupportAgent,
            'is_active' => true,
        ]);

        $superToken = $super->createToken('staff-api', ['staff'])->plainTextToken;
        $supportToken = $support->createToken('staff-api', ['staff'])->plainTextToken;

        $this->withToken($superToken)->getJson('/api/v1/admin/auth/me')
            ->assertOk()
            ->assertJsonPath('staff.email', 'ops-super@venance.ng')
            ->assertJsonPath('staff.role', 'super_admin');

        $this->withToken($superToken)->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonStructure([
                'emergency_pause',
                'swaps_enabled',
                'store_enabled',
                'earn_enabled',
                'loans_enabled',
                'counts' => ['users', 'pending_kyc', 'escrow_exceptions', 'pending_releases', 'pending_refunds', 'open_disputes', 'open_risk_alerts'],
            ]);

        foreach (['users', 'kyc/cases', 'risk/alerts', 'escrow/releases', 'escrow/refunds', 'disputes', 'market/trades', 'store/orders'] as $path) {
            $this->withToken($superToken)->getJson("/api/v1/admin/{$path}")->assertOk();
        }

        // Reset cached Sanctum guard between different staff tokens in the same test process
        $this->app['auth']->forgetGuards();

        // Support agent cannot access audit logs, settings updates, or escrow release queue
        $this->withToken($supportToken)->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->withToken($supportToken)->getJson('/api/v1/admin/escrow/releases')->assertForbidden();
        $this->withToken($supportToken)->patchJson('/api/v1/admin/settings', [
            'settings' => [['key' => 'otp_enabled', 'value' => 'true']],
            'reason' => 'Unauthorized check',
        ])->assertForbidden();
        $this->withToken($supportToken)->getJson('/api/v1/admin/users')->assertOk();

        // Super admin can read and update system settings with audit logging
        $this->app['auth']->forgetGuards();
        $this->withToken($superToken)->getJson('/api/v1/admin/settings')
            ->assertOk()
            ->assertJsonStructure(['settings', 'runtime']);

        $this->withToken($superToken)->patchJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'wallet_change_cooldown_hours', 'value' => '6', 'value_type' => 'integer'],
                ['key' => 'otp_enabled', 'value' => 'false', 'value_type' => 'boolean'],
            ],
            'reason' => 'Adjust security cooldown via admin settings test',
        ])->assertOk()
            ->assertJsonPath('updated.wallet_change_cooldown_hours', '6')
            ->assertJsonPath('updated.otp_enabled', 'false');

        $this->getJson('/api/v1/auth/config')
            ->assertOk()
            ->assertJsonPath('wallet_change_cooldown_hours', 6);
    }

    public function test_customer_can_update_profile_details_and_security_pin(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->create([
            'phone' => '+2348082223344',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 0,
        ]);
        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => 'Ade',
            'last_name' => 'Ola',
            'country_code' => 'NG',
        ]);

        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        $this->withToken($token)->patchJson('/api/v1/me', [
            'first_name' => 'Adebayo',
            'middle_name' => 'Kemi',
            'last_name' => 'Olawale',
            'recovery_email' => 'adebayo@venance.ng',
            'date_of_birth' => '1993-04-12',
        ])->assertOk()
            ->assertJsonPath('user.recovery_email', 'adebayo@venance.ng')
            ->assertJsonPath('user.profile.first_name', 'Adebayo')
            ->assertJsonPath('user.profile.date_of_birth', '1993-04-12');

        $this->withToken($token)->postJson('/api/v1/me/pin', [
            'current_pin' => '999999',
            'new_pin' => '246810',
        ])->assertUnprocessable();

        $this->withToken($token)->postJson('/api/v1/me/pin', [
            'current_pin' => '123456',
            'new_pin' => '246810',
        ])->assertOk();

        $this->withToken($token)->postJson('/api/v1/auth/login', [
            'phone' => '+2348082223344',
            'pin' => '246810',
        ])->assertOk();
    }

    public function test_staff_bootstrap_command_creates_admin_with_mfa_and_alert_resolution_works(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('venance:staff-bootstrap', [
            'email' => 'cli-admin@venance.ng',
            '--name' => 'CLI Super Admin',
            '--role' => 'super_admin',
            '--password' => 'CliStrongPass!123',
            '--enable-mfa' => true,
        ])->assertExitCode(0);

        $staff = StaffUser::query()->where('email', 'cli-admin@venance.ng')->firstOrFail();
        $this->assertNotNull($staff->totp_enabled_at);
        $this->assertNotNull($staff->totp_secret);

        $alert = \App\Domains\RiskCompliance\Models\RiskAlert::query()->create([
            'alert_type' => 'manual_review_check',
            'severity' => 'medium',
            'status' => 'open',
            'details' => ['note' => 'audit check'],
        ]);

        $token = $staff->createToken('staff-api', ['staff'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/admin/store/products')
            ->assertOk()
            ->assertJsonStructure(['products']);

        $this->withToken($token)
            ->postJson("/api/v1/admin/risk/alerts/{$alert->id}/resolve", [
                'notes' => 'Reviewed and cleared by risk team',
            ])
            ->assertOk()
            ->assertJsonPath('alert.status', 'resolved');
    }
}
