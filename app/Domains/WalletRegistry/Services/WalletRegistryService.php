<?php

declare(strict_types=1);

namespace App\Domains\WalletRegistry\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WalletRegistryService
{
    public const string ZERO_ADDRESS = '0x0000000000000000000000000000000000000000';

    public function __construct(
        private readonly AdminAuditService $audit,
    ) {
    }

    public function registerOrReplace(
        User $user,
        string $rawAddress,
        ?string $label = null,
        ?Request $request = null,
    ): UserWalletAddress {
        $address = $this->normalizeAddress($rawAddress);
        $chainId = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613));

        if ($user->recovery_cooldown_until !== null && $user->recovery_cooldown_until->isFuture()) {
            throw ValidationException::withMessages([
                'address' => ['Wallet changes are temporarily locked during account recovery cooldown until '.$user->recovery_cooldown_until->toIso8601String().'.'],
            ]);
        }

        $network = BlockchainNetwork::query()
            ->where('chain_id', $chainId)
            ->where('is_active', true)
            ->first();

        if ($network === null) {
            throw ValidationException::withMessages([
                'address' => ['VeryChain network configuration is unavailable.'],
            ]);
        }

        return DB::transaction(function () use ($user, $network, $address, $label, $request): UserWalletAddress {
            $conflict = UserWalletAddress::query()
                ->where('active_address_lock', $address)
                ->first();

            if ($conflict !== null && (int) $conflict->user_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'address' => ['This public VeryChain address is already linked to another account.'],
                ]);
            }

            if ($conflict !== null && (int) $conflict->user_id === (int) $user->id) {
                if ($label !== null && $label !== $conflict->label) {
                    $conflict->label = $label;
                    $conflict->save();
                }

                return $conflict;
            }

            $activeWallets = UserWalletAddress::query()
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get();

            $cooldownHours = SystemSetting::getInt(
                'wallet_change_cooldown_hours',
                (int) config('venance.wallet.change_cooldown_hours', 4),
            );
            $latestDeactivated = UserWalletAddress::query()
                ->where('user_id', $user->id)
                ->where('is_active', false)
                ->whereNotNull('cooling_off_until')
                ->orderByDesc('cooling_off_until')
                ->first();

            if ($latestDeactivated !== null && $latestDeactivated->cooling_off_until?->isFuture()) {
                throw ValidationException::withMessages([
                    'address' => ['Wallet address changes are in a security cooling-off window until '.$latestDeactivated->cooling_off_until->toIso8601String().'.'],
                ]);
            }

            $maxActive = max(1, PlatformSettingsCatalog::int('wallet_max_active_per_user', (int) config('venance.wallet.max_active_per_user', 1)));
            $before = null;

            if ($activeWallets->count() >= $maxActive) {
                // Enforce cooling-off check on active replacement as well.
                foreach ($activeWallets as $existing) {
                    if ($existing->cooling_off_until !== null && $existing->cooling_off_until->isFuture()) {
                        throw ValidationException::withMessages([
                            'address' => ['Existing linked wallet is within its cooling-off window until '.$existing->cooling_off_until->toIso8601String().'.'],
                        ]);
                    }
                    $before = ['previous_address' => $existing->address];
                    $existing->is_active = false;
                    $existing->is_primary = false;
                    $existing->active_address_lock = null;
                    $existing->deactivated_at = now();
                    $existing->save();
                }
            }

            $wallet = UserWalletAddress::query()->create([
                'user_id' => $user->id,
                'network_id' => $network->id,
                'address' => $address,
                'active_address_lock' => $address,
                'label' => $label,
                'is_primary' => true,
                'is_active' => true,
                'cooling_off_until' => $cooldownHours > 0 ? now()->addHours($cooldownHours) : null,
            ]);

            $this->audit->record(
                actorType: User::class,
                actorId: (int) $user->id,
                action: 'wallet.linked',
                targetType: UserWalletAddress::class,
                targetId: $wallet->id,
                beforeState: $before,
                afterState: ['address' => $wallet->address, 'chain_id' => $network->chain_id],
                request: $request,
            );

            return $wallet;
        });
    }

    public function remove(User $user, UserWalletAddress $wallet, ?Request $request = null): void
    {
        if ((int) $wallet->user_id !== (int) $user->id || ! $wallet->is_active) {
            throw ValidationException::withMessages([
                'wallet' => ['Active linked wallet not found.'],
            ]);
        }

        if ($wallet->cooling_off_until !== null && $wallet->cooling_off_until->isFuture()) {
            throw ValidationException::withMessages([
                'wallet' => ['Wallet cannot be removed during the security cooling-off window until '.$wallet->cooling_off_until->toIso8601String().'.'],
            ]);
        }

        DB::transaction(function () use ($user, $wallet, $request): void {
            $cooldownHours = SystemSetting::getInt(
                'wallet_change_cooldown_hours',
                (int) config('venance.wallet.change_cooldown_hours', 4),
            );
            $before = ['address' => $wallet->address];

            $wallet->is_active = false;
            $wallet->is_primary = false;
            $wallet->active_address_lock = null;
            $wallet->deactivated_at = now();
            $wallet->cooling_off_until = $cooldownHours > 0 ? now()->addHours($cooldownHours) : null;
            $wallet->save();

            $this->audit->record(
                actorType: User::class,
                actorId: (int) $user->id,
                action: 'wallet.removed',
                targetType: UserWalletAddress::class,
                targetId: $wallet->id,
                beforeState: $before,
                afterState: ['deactivated_at' => $wallet->deactivated_at?->toIso8601String()],
                request: $request,
            );
        });
    }

    private function normalizeAddress(string $raw): string
    {
        $normalized = strtolower(trim($raw));
        if (! preg_match('/^0x[0-9a-f]{40}$/', $normalized) || $normalized === self::ZERO_ADDRESS) {
            throw ValidationException::withMessages([
                'address' => ['Provide a valid non-zero EVM VeryChain address (0x followed by 40 hex characters).'],
            ]);
        }

        return $normalized;
    }
}
