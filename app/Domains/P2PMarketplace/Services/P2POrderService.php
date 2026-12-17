<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\Escrow\Models\EscrowWalletConfiguration;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Models\P2POrderEvent;
use App\Domains\PaymentVerification\Models\PaymentRecord;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Domains\WalletRegistry\Models\UserWalletAddress;
use App\Domains\WalletRegistry\Services\WalletRegistryService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class P2POrderService
{
    public const string WEI_PER_VERY = '1000000000000000000';

    public function createOrder(
        User $taker,
        P2PAdvertisement $ad,
        string $baseVeryAmountWei,
        string $buyerDestinationAddress,
        ?int $takerPayoutAccountId = null,
    ): P2POrder {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw ValidationException::withMessages([
                'order' => ['New P2P orders are temporarily paused for maintenance.'],
            ]);
        }

        $normalizedBuyerDest = strtolower(trim($buyerDestinationAddress));
        if (! preg_match('/^0x[0-9a-f]{40}$/', $normalizedBuyerDest) || $normalizedBuyerDest === WalletRegistryService::ZERO_ADDRESS) {
            throw ValidationException::withMessages([
                'buyer_destination_address' => ['Provide a valid VeryChain receiving address to lock on this order.'],
            ]);
        }

        $requestedWei = WeiAmount::fromWei($baseVeryAmountWei);

        return DB::transaction(function () use (
            $taker,
            $ad,
            $requestedWei,
            $normalizedBuyerDest,
            $takerPayoutAccountId,
        ): P2POrder {
            /** @var P2PAdvertisement $lockedAd */
            $lockedAd = P2PAdvertisement::query()->lockForUpdate()->findOrFail($ad->id);

            if ((int) $lockedAd->user_id === (int) $taker->id) {
                throw ValidationException::withMessages(['order' => ['Self-trading against your own advertisement is prohibited.']]);
            }

            if ($lockedAd->status !== 'active') {
                throw ValidationException::withMessages(['order' => ['Advertisement is not active.']]);
            }

            $available = WeiAmount::fromWei($this->normalizeInt((string) $lockedAd->available_quantity_wei));
            $min = WeiAmount::fromWei($this->normalizeInt((string) $lockedAd->min_order_wei));
            $max = WeiAmount::fromWei($this->normalizeInt((string) $lockedAd->max_order_wei));

            if ($requestedWei->lt($min) || $requestedWei->gt($max) || $requestedWei->gt($available)) {
                throw ValidationException::withMessages(['amount_wei' => ['Order quantity is outside advertisement bounds or available liquidity.']]);
            }

            // Identify VERY seller (deposits to escrow) vs VERY buyer (receives VERY, pays NGN).
            $verySellerId = $lockedAd->side === AdSide::Sell ? (int) $lockedAd->user_id : (int) $taker->id;
            $veryBuyerId = $lockedAd->side === AdSide::Sell ? (int) $taker->id : (int) $lockedAd->user_id;

            $sellerWallet = UserWalletAddress::query()
                ->where('user_id', $verySellerId)
                ->where('is_active', true)
                ->first();

            if ($sellerWallet === null) {
                throw ValidationException::withMessages([
                    'wallet' => ['The VERY seller must have an active linked VeryChain address before opening an escrow order.'],
                ]);
            }

            $buyerWalletExists = UserWalletAddress::query()
                ->where('user_id', $veryBuyerId)
                ->where('is_active', true)
                ->exists();

            if (! $buyerWalletExists) {
                throw ValidationException::withMessages([
                    'wallet' => ['Both VERY buyer and VERY seller must have an active linked VeryChain wallet address before opening a P2P order.'],
                ]);
            }

            $payoutId = $lockedAd->side === AdSide::Sell ? $lockedAd->payout_account_id : $takerPayoutAccountId;
            $payoutAccount = UserPayoutAccount::query()
                ->where('id', $payoutId)
                ->where('user_id', $verySellerId)
                ->where('is_active', true)
                ->where('kyc_name_matched', true)
                ->first();

            if ($payoutAccount === null) {
                throw ValidationException::withMessages([
                    'payout_account_id' => ['A verified KYC-name-matched Nigerian bank payout account is required for the NGN recipient.'],
                ]);
            }

            $escrowConfig = EscrowWalletConfiguration::query()->where('is_active', true)->lockForUpdate()->first();
            $escrowAddress = $escrowConfig?->address ?? PlatformSettingsCatalog::activeEscrowAddress();
            $maxLiability = WeiAmount::fromWei($this->normalizeInt($escrowConfig?->max_liability_wei ?? PlatformSettingsCatalog::string('escrow_max_liability_wei', (string) config('venance.escrow.max_liability_wei'))));
            $currentLiability = WeiAmount::fromWei($this->normalizeInt($escrowConfig?->current_open_liability_wei ?? '0'));

            $suffixWei = $this->allocateUniqueSuffix($requestedWei);
            $expectedDeposit = $requestedWei->add($suffixWei);

            if ($maxLiability->isZero() || $currentLiability->add($expectedDeposit)->gt($maxLiability)) {
                throw ValidationException::withMessages([
                    'order' => ['Shared escrow exposure limit reached; new escrow orders are temporarily capped.'],
                ]);
            }

            if ($escrowConfig !== null) {
                $escrowConfig->current_open_liability_wei = $currentLiability->add($expectedDeposit)->toWei();
                $escrowConfig->save();
            }

            // Compute fiat NGN kobo and VERY fee strictly in bcmath integer arithmetic.
            $fiatKobo = bcdiv(
                bcmul($requestedWei->toWei(), (string) $lockedAd->price_kobo_per_very, 0),
                self::WEI_PER_VERY,
                0,
            );
            $feeBps = (string) PlatformSettingsCatalog::int('p2p_fee_bps', (int) config('venance.p2p.fee_bps', 50));
            $feeWei = bcdiv(bcmul($requestedWei->toWei(), $feeBps, 0), '10000', 0);

            $lockedAd->available_quantity_wei = $available->sub($requestedWei)->toWei();
            if ($lockedAd->available_quantity_wei === '0') {
                $lockedAd->status = 'paused';
            }
            $lockedAd->save();

            $depositMinutes = max(1, PlatformSettingsCatalog::int('p2p_deposit_deadline_minutes', (int) config('venance.p2p.deposit_deadline_minutes', 30)));

            $order = P2POrder::query()->create([
                'reference' => 'VN-'.strtoupper(Str::random(10)),
                'advertisement_id' => $lockedAd->id,
                'maker_id' => $lockedAd->user_id,
                'taker_id' => $taker->id,
                'very_seller_id' => $verySellerId,
                'very_buyer_id' => $veryBuyerId,
                'seller_linked_address' => $sellerWallet->address,
                'buyer_destination_address' => $normalizedBuyerDest,
                'payout_account_id' => $payoutAccount->id,
                'escrow_address' => $escrowAddress,
                'price_kobo_per_very' => $lockedAd->price_kobo_per_very,
                'base_very_amount_wei' => $requestedWei->toWei(),
                'unique_suffix_wei' => $suffixWei->toWei(),
                'expected_deposit_wei' => $expectedDeposit->toWei(),
                'open_expected_deposit_lock' => $expectedDeposit->toWei(),
                'fiat_amount_kobo' => (int) $fiatKobo,
                'fee_wei' => $feeWei,
                'status' => OrderStatus::AwaitingVeryDeposit,
                'deposit_deadline_at' => now()->addMinutes($depositMinutes),
            ]);

            P2POrderEvent::query()->create([
                'order_id' => $order->id,
                'from_status' => OrderStatus::Created->value,
                'to_status' => OrderStatus::AwaitingVeryDeposit->value,
                'actor_type' => User::class,
                'actor_id' => $taker->id,
                'note' => 'Order created with locked buyer destination and deterministic escrow deposit suffix.',
                'created_at' => now(),
            ]);

            return $order;
        });
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function transition(
        P2POrder $order,
        OrderStatus $nextStatus,
        string $actorType,
        ?int $actorId = null,
        ?string $note = null,
        ?array $metadata = null,
    ): P2POrder {
        return DB::transaction(function () use ($order, $nextStatus, $actorType, $actorId, $note, $metadata): P2POrder {
            /** @var P2POrder $locked */
            $locked = P2POrder::query()->lockForUpdate()->findOrFail($order->id);
            $current = $locked->status;

            if (! $current->canTransitionTo($nextStatus)) {
                throw ValidationException::withMessages([
                    'status' => ["Invalid order state transition from {$current->value} to {$nextStatus->value}."],
                ]);
            }

            $locked->status = $nextStatus;
            if ($nextStatus === OrderStatus::EscrowFunded) {
                $locked->escrow_funded_at = now();
            } elseif ($nextStatus === OrderStatus::AwaitingSettlementPayment) {
                $paymentMinutes = max(1, PlatformSettingsCatalog::int('p2p_payment_deadline_minutes', (int) config('venance.p2p.payment_deadline_minutes', 30)));
                $locked->payment_deadline_at = now()->addMinutes($paymentMinutes);
            } elseif ($nextStatus === OrderStatus::Completed) {
                $locked->completed_at = now();
            } elseif ($nextStatus === OrderStatus::Cancelled) {
                $locked->cancelled_at = now();
            }

            if ($current->isOpenEscrowLiability() && ! $nextStatus->isOpenEscrowLiability()) {
                $locked->open_expected_deposit_lock = null;
                $escrowConfig = EscrowWalletConfiguration::query()
                    ->where('address', $locked->escrow_address)
                    ->lockForUpdate()
                    ->first();
                if ($escrowConfig !== null) {
                    $cur = WeiAmount::fromWei($this->normalizeInt((string) $escrowConfig->current_open_liability_wei));
                    $exp = WeiAmount::fromWei($this->normalizeInt((string) $locked->expected_deposit_wei));
                    $escrowConfig->current_open_liability_wei = $cur->gte($exp) ? $cur->sub($exp)->toWei() : '0';
                    $escrowConfig->save();
                }
            }
            $locked->save();

            P2POrderEvent::query()->create([
                'order_id' => $locked->id,
                'from_status' => $current->value,
                'to_status' => $nextStatus->value,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'note' => $note,
                'metadata' => $metadata,
                'created_at' => now(),
            ]);

            return $locked;
        });
    }

    public function cancelBeforeDeposit(P2POrder $order, User $actor): P2POrder
    {
        if (! in_array((int) $actor->id, [(int) $order->maker_id, (int) $order->taker_id], true)) {
            throw ValidationException::withMessages(['order' => ['You are not a participant on this order.']]);
        }

        return DB::transaction(function () use ($order, $actor): P2POrder {
            /** @var P2POrder $locked */
            $locked = P2POrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! in_array($locked->status, [OrderStatus::Created, OrderStatus::AwaitingVeryDeposit], true)) {
                throw ValidationException::withMessages([
                    'order' => ['Order cannot be self-cancelled after deposit submission or escrow funding.'],
                ]);
            }

            /** @var P2PAdvertisement $ad */
            $ad = P2PAdvertisement::query()->lockForUpdate()->findOrFail($locked->advertisement_id);
            $restored = WeiAmount::fromWei($this->normalizeInt((string) $ad->available_quantity_wei))
                ->add(WeiAmount::fromWei($this->normalizeInt((string) $locked->base_very_amount_wei)));
            $ad->available_quantity_wei = $restored->toWei();
            if ($ad->status === 'paused') {
                $ad->status = 'active';
            }
            $ad->save();

            return $this->transition(
                $locked,
                OrderStatus::Cancelled,
                User::class,
                (int) $actor->id,
                'Cancelled prior to escrow deposit.',
            );
        });
    }

    public function markPaymentSent(
        P2POrder $order,
        User $buyer,
        string $paymentReference,
        ?string $evidencePath = null,
        ?string $notes = null,
    ): P2POrder {
        if ((int) $buyer->id !== (int) $order->very_buyer_id) {
            throw ValidationException::withMessages(['order' => ['Only the VERY buyer (NGN payer) can mark payment sent.']]);
        }

        return DB::transaction(function () use ($order, $buyer, $paymentReference, $evidencePath, $notes): P2POrder {
            /** @var P2POrder $locked */
            $locked = P2POrder::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->status !== OrderStatus::AwaitingSettlementPayment) {
                throw ValidationException::withMessages([
                    'order' => ['Settlement payment can only be marked sent after escrow is confirmed on-chain.'],
                ]);
            }

            PaymentRecord::query()->create([
                'order_id' => $locked->id,
                'payer_user_id' => $buyer->id,
                'payout_account_id' => $locked->payout_account_id,
                'amount_kobo' => $locked->fiat_amount_kobo,
                'currency_code' => 'NGN',
                'payment_reference' => trim($paymentReference),
                'evidence_path' => $evidencePath,
                'verification_source' => 'manual_counterparty',
                'status' => 'under_verification',
                'notes' => $notes,
            ]);

            $this->transition($locked, OrderStatus::PaymentMarkedSent, User::class, (int) $buyer->id, 'Buyer marked NGN transfer sent.');

            return $this->transition(
                $locked,
                OrderStatus::PaymentUnderVerification,
                User::class,
                (int) $buyer->id,
                'Awaiting NGN settlement verification; screenshots are not proof of settlement.',
            );
        });
    }

    private function allocateUniqueSuffix(WeiAmount $base): WeiAmount
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $suffix = WeiAmount::fromWei((string) random_int(1_000_000_000_001, 9_999_999_999_999));
            $candidate = $base->add($suffix)->toWei();
            if (! P2POrder::query()->where('open_expected_deposit_lock', $candidate)->exists()) {
                return $suffix;
            }
        }

        throw ValidationException::withMessages(['order' => ['Unable to allocate unique escrow suffix; retry order creation.']]);
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
