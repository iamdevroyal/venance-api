<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Domains\IdentityAccess\Models\UserProfile;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthConfigAndWalletCooldownTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_config_allows_phone_registration_without_otp_when_provider_disabled(): void
    {
        $this->seed(DatabaseSeeder::class);

        Config::set('venance.auth.otp_enabled', false);

        $this->getJson('/api/v1/auth/config')
            ->assertOk()
            ->assertJsonPath('otp_enabled', false)
            ->assertJsonPath('otp_provider', 'none')
            ->assertJsonPath('wallet_change_cooldown_hours', 4);

        $this->postJson('/api/v1/auth/otp/request', [
            'phone' => '08091234567',
            'purpose' => 'register',
        ])->assertStatus(503);

        $reg = $this->postJson('/api/v1/auth/register', [
            'phone' => '08091234567',
            'pin' => '246810',
            'first_name' => 'Amaka',
            'last_name' => 'Eze',
            'consents' => [
                'tos_version' => '2026.12.1',
                'privacy_version' => '2026.12.1',
                'risk_disclosure_version' => '2026.12.1',
            ],
        ])->assertCreated();

        $this->assertNotEmpty($reg->json('token'));
        $this->assertNull($reg->json('user.phone_verified_at'));

        $this->postJson('/api/v1/auth/login-otp', [
            'phone' => '08091234567',
            'otp_code' => '123456',
            'pin' => '246810',
        ])->assertStatus(503);
    }

    public function test_wallet_cooldown_is_four_hours_and_relink_cooldown_is_surfaced(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->create([
            'phone' => '+2348080009999',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 1,
            'phone_verified_at' => now(),
        ]);
        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => 'Kola',
            'last_name' => 'Bello',
            'country_code' => 'NG',
        ]);

        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        $linked = $this->withToken($token)
            ->postJson('/api/v1/wallets', [
                'address' => '0x4444444444444444444444444444444444444444',
            ])
            ->assertCreated();

        $walletId = $linked->json('wallet.id');
        $coolUntil = $linked->json('wallet.cooling_off_until');
        $this->assertNotNull($coolUntil);

        // Travel 5 hours forward (> 4-hour default cooldown) to verify removal unlocks cleanly.
        $this->travel(5)->hours();

        $this->withToken($token)
            ->deleteJson("/api/v1/wallets/{$walletId}")
            ->assertNoContent();

        $afterDelete = $this->withToken($token)
            ->getJson('/api/v1/wallets')
            ->assertOk()
            ->assertJsonPath('change_cooldown_hours', 4);

        $this->assertNotNull($afterDelete->json('relink_cooling_off_until'));

        // Immediately linking another wallet right after removal is blocked by the new 4h cooldown.
        $this->withToken($token)
            ->postJson('/api/v1/wallets', [
                'address' => '0x5555555555555555555555555555555555555555',
            ])
            ->assertUnprocessable();
    }

    public function test_payout_account_resolve_prefills_from_paystack_and_flags_kyc_match(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->create([
            'phone' => '+2348081119999',
            'pin_hash' => Hash::make('123456'),
            'status' => AccountStatus::Active,
            'kyc_tier' => 1,
            'phone_verified_at' => now(),
        ]);
        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => 'Ngozi',
            'last_name' => 'Okonkwo',
            'country_code' => 'NG',
        ]);

        $token = $user->createToken('customer-api', ['customer'])->plainTextToken;

        Config::set('venance.payment.paystack_secret_key', 'sk_test_resolve_123');
        Config::set('venance.payment.paystack_base_url', 'https://api.paystack.co');

        Http::fake([
            'https://api.paystack.co/bank/resolve*' => Http::sequence()
                ->push([
                    'status' => true,
                    'message' => 'Account number resolved',
                    'data' => [
                        'account_number' => '0123456789',
                        'account_name' => 'NGOZI OKONKWO',
                    ],
                ], 200)
                ->push([
                    'status' => true,
                    'message' => 'Account number resolved',
                    'data' => [
                        'account_number' => '0987654321',
                        'account_name' => 'ADEBAYO MUSA',
                    ],
                ], 200),
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/payout-accounts/resolve?bank_code=058&account_number=0123456789')
            ->assertOk()
            ->assertJsonPath('resolved', true)
            ->assertJsonPath('account_name', 'NGOZI OKONKWO')
            ->assertJsonPath('kyc_name_matched', true)
            ->assertJsonPath('source', 'paystack');

        $this->withToken($token)
            ->getJson('/api/v1/payout-accounts/resolve?bank_code=058&account_number=0987654321')
            ->assertOk()
            ->assertJsonPath('resolved', true)
            ->assertJsonPath('account_name', 'ADEBAYO MUSA')
            ->assertJsonPath('kyc_name_matched', false);
    }
}
