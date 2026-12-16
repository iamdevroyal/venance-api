<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        // Support agent cannot access audit logs or escrow release queue
        $this->withToken($supportToken)->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->withToken($supportToken)->getJson('/api/v1/admin/escrow/releases')->assertForbidden();
        $this->withToken($supportToken)->getJson('/api/v1/admin/users')->assertOk();
    }
}
