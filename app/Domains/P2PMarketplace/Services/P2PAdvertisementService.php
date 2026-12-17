<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class P2PAdvertisementService
{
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
        if ($min->lt($platformMin)) {
            throw ValidationException::withMessages(['min_order_wei' => ['Minimum order is below platform minimum.']]);
        }
        if ($max->lt($min) || $total->lt($min)) {
            throw ValidationException::withMessages(['max_order_wei' => ['Invalid advertisement min/max/total quantity bounds.']]);
        }

        if ($side === AdSide::Sell) {
            if (! $maker->activeWallet()->exists()) {
                throw ValidationException::withMessages(['wallet' => ['VERY sellers must link a unique VeryChain wallet address first.']]);
            }

            $payout = UserPayoutAccount::query()
                ->where('id', $payoutAccountId)
                ->where('user_id', $maker->id)
                ->where('is_active', true)
                ->where('kyc_name_matched', true)
                ->first();

            if ($payout === null) {
                throw ValidationException::withMessages(['payout_account_id' => ['VERY sellers must select a KYC-name-matched Nigerian payout bank account.']]);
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
}
