<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Wallet;

use App\Domains\BalanceSync\Models\WalletBalanceSnapshot;
use App\Domains\BalanceSync\Services\BalanceSyncService;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Domains\WalletRegistry\Services\WalletRegistryService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LinkedWalletController extends Controller
{
    public function __construct(
        private readonly WalletRegistryService $walletRegistry,
        private readonly BalanceSyncService $balanceSync,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $wallets = UserWalletAddress::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->with(['network', 'latestSnapshot'])
            ->get()
            ->map(function (UserWalletAddress $wallet): array {
                $snapshot = $this->balanceSync->sync($wallet, false);

                return $this->formatWallet($wallet, $snapshot);
            })
            ->values();

        return response()->json([
            'wallets' => $wallets,
            'poll_interval_seconds' => (int) config('venance.wallet.poll_interval_seconds', 30),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address' => ['required', 'string', 'max:64'],
            'label' => ['nullable', 'string', 'max:64'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        $wallet = $this->walletRegistry->registerOrReplace(
            user: $user,
            rawAddress: $validated['address'],
            label: $validated['label'] ?? null,
            request: $request,
        );

        $snapshot = $this->balanceSync->sync($wallet->load('network'), true);

        return response()->json([
            'wallet' => $this->formatWallet($wallet, $snapshot),
        ], Response::HTTP_CREATED);
    }

    public function refresh(Request $request, UserWalletAddress $wallet): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        if ((int) $wallet->user_id !== (int) $user->id || ! $wallet->is_active) {
            return response()->json(['message' => 'Linked wallet not found.'], Response::HTTP_NOT_FOUND);
        }

        $snapshot = $this->balanceSync->sync($wallet->load('network'), true);

        return response()->json([
            'wallet' => $this->formatWallet($wallet, $snapshot),
        ]);
    }

    public function destroy(Request $request, UserWalletAddress $wallet): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $this->walletRegistry->remove($user, $wallet, $request);

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatWallet(UserWalletAddress $wallet, WalletBalanceSnapshot $snapshot): array
    {
        $weiString = $this->normalizeIntegerString((string) $snapshot->balance_wei);
        $wei = WeiAmount::fromWei($weiString);

        return [
            'id' => $wallet->id,
            'network' => $wallet->network?->name ?? (string) config('verychain.network_name', 'Verychain'),
            'chain_id' => $wallet->network?->chain_id ?? (int) config('verychain.chain_id', 4613),
            'address' => $wallet->address,
            'label' => $wallet->label,
            'is_primary' => $wallet->is_primary,
            'is_read_only' => true,
            'balance_wei' => $wei->toWei(),
            'balance_very' => $wei->toVeryString(),
            'is_stale' => $snapshot->is_stale,
            'status_note' => $snapshot->error_message,
            'block_number' => $snapshot->block_number,
            'last_synced_at' => $snapshot->synced_at?->toIso8601String(),
            'cooling_off_until' => $wallet->cooling_off_until?->toIso8601String(),
            'balance_semantics_notice' => 'Read-only on-chain VeryChain balance. Not held by Venance and cannot be spent internally.',
        ];
    }

    private function normalizeIntegerString(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
