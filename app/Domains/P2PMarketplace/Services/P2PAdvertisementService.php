<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\MarketData\Services\PriceOracleService;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class P2PAdvertisementService
{
    public function __construct(
        private readonly BlockchainGatewayInterface $gateway,
        private readonly PriceOracleService $oracle,
    ) {
    }

    public function create(
        User $maker,
        AdSide $side,
        int $priceKoboPerVery,
        string $totalQuantityWei,
        string $minOrderWei,
        string $maxOrderWei,
        ?int $payoutAccountId = null,
        ?string $terms = null,
    ): P2PAdvertisement {
        $total = WeiAmount::fromWei($totalQuantityWei);
        $min = WeiAmount::fromWei($minOrderWei);
        $max = WeiAmount::fromWei($maxOrderWei);
        $platformMin = WeiAmount::fromWei(PlatformSettingsCatalog::string('p2p_min_order_wei', (string) config('venance.p2p.min_order_wei', '1000000000000000000')));

        if ($priceKoboPerVery <= 0) {
            throw ValidationException::withMessages(['price_kobo_per_very' => ['Price must be positive.']]);
        }

        $globalRef = $this->oracle->getGlobalReference(false);
        if ($globalRef['band_mode'] === 'fixed_peg' && $priceKoboPerVery !== (int) $globalRef['reference_kobo_per_very']) {
            throw ValidationException::withMessages([
                'price_kobo_per_very' => ["Fixed price peg is active ({$globalRef['reference_kobo_per_very']} kobo per VERY)."],
            ]);
        }
        if ($globalRef['band_mode'] === 'collar' && $globalRef['min_allowed_kobo'] !== null && $globalRef['max_allowed_kobo'] !== null) {
            $minKobo = (int) $globalRef['min_allowed_kobo'];
            $maxKobo = (int) $globalRef['max_allowed_kobo'];
            if ($priceKoboPerVery < $minKobo || $priceKoboPerVery > $maxKobo) {
                $minNgn = number_format($minKobo / 100, 2);
                $maxNgn = number_format($maxKobo / 100, 2);
                throw ValidationException::withMessages([
                    'price_kobo_per_very' => ["Price must be within the global P2P price collar (NGN {$minNgn} - NGN {$maxNgn} per VERY)."],
                ]);
            }
        }
        if ($min->lt($platformMin)) {
            throw ValidationException::withMessages(['min_order_wei' => ['Minimum order is below platform minimum.']]);
        }
        if ($max->lt($min) || $total->lt($min)) {
            throw ValidationException::withMessages(['max_order_wei' => ['Invalid advertisement min/max/total quantity bounds.']]);
        }

        $activeWallet = $maker->activeWallet()->first();
        if ($activeWallet === null) {
            throw ValidationException::withMessages([
                'wallet' => ['Link an active VeryChain wallet address before posting any P2P advertisement.'],
            ]);
        }

        if ($side === AdSide::Sell) {
            $payout = UserPayoutAccount::query()
                ->where('id', $payoutAccountId)
                ->where('user_id', $maker->id)
                ->where('is_active', true)
                ->where('kyc_name_matched', true)
                ->first();

            if ($payout === null) {
                throw ValidationException::withMessages(['payout_account_id' => ['VERY sellers must select a KYC-name-matched Nigerian payout bank account.']]);
            }

            try {
                $balanceResult = $this->gateway->getNativeBalance($activeWallet->address);
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'total_quantity_wei' => ['Unable to verify your live VeryChain wallet balance right now. Please try again.'],
                ]);
            }

            $reservedAdsWei = '0';
            foreach (P2PAdvertisement::query()
                ->where('user_id', $maker->id)
                ->where('side', 'sell')
                ->whereIn('status', ['active', 'paused'])
                ->get(['available_quantity_wei']) as $existingAd) {
                $reservedAdsWei = bcadd($reservedAdsWei, WeiAmount::fromWei($this->normalizeInt((string) $existingAd->available_quantity_wei))->toWei(), 0);
            }

            $reservedOrdersWei = '0';
            foreach (P2POrder::query()
                ->where('very_seller_id', $maker->id)
                ->whereIn('status', ['created', 'awaiting_very_deposit'])
                ->get(['base_very_amount_wei']) as $openOrder) {
                $reservedOrdersWei = bcadd($reservedOrdersWei, WeiAmount::fromWei($this->normalizeInt((string) $openOrder->base_very_amount_wei))->toWei(), 0);
            }

            $totalReservedWei = bcadd($reservedAdsWei, $reservedOrdersWei, 0);
            $requiredWei = bcadd($totalReservedWei, $total->toWei(), 0);
            if (bccomp($requiredWei, $balanceResult->balance->toWei(), 0) > 0) {
                $availableWei = bccomp($balanceResult->balance->toWei(), $totalReservedWei, 0) > 0
                    ? bcsub($balanceResult->balance->toWei(), $totalReservedWei, 0)
                    : '0';
                $availFormatted = WeiAmount::fromWei($availableWei)->toVeryString();
                $walletFormatted = $balanceResult->balance->toVeryString();
                throw ValidationException::withMessages([
                    'total_quantity_wei' => ["Insufficient linked VERY balance ({$walletFormatted} VERY on-chain; {$availFormatted} VERY unreserved after open sell ads and orders)."],
                ]);
            }
        }

        $method = PaymentMethod::query()->where('code', 'ngn_bank_transfer')->where('is_active', true)->firstOrFail();

        return P2PAdvertisement::query()->create([
            'user_id' => $maker->id,
            'side' => $side,
            'asset_code' => 'VERY',
            'fiat_currency' => 'NGN',
            'price_kobo_per_very' => $priceKoboPerVery,
            'total_quantity_wei' => $total->toWei(),
            'available_quantity_wei' => $total->toWei(),
            'min_order_wei' => $min->toWei(),
            'max_order_wei' => $max->toWei(),
            'payment_method_id' => $method->id,
            'payout_account_id' => $payoutAccountId,
            'terms' => $terms,
            'status' => 'active',
        ]);
    }

    private function normalizeInt(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = explode('.', $value)[0];
        }

        return $value === '' ? '0' : $value;
    }
}
