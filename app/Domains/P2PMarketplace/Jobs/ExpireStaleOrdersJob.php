<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Jobs;

use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Services\P2POrderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ExpireStaleOrdersJob implements ShouldQueue
{
    use Queueable;

    public function handle(P2POrderService $orderService): void
    {
        $unfundedExpired = P2POrder::query()
            ->where('status', OrderStatus::AwaitingVeryDeposit->value)
            ->where('deposit_deadline_at', '<=', now())
            ->get();

        foreach ($unfundedExpired as $order) {
            DB::transaction(function () use ($order, $orderService): void {
                /** @var P2POrder $locked */
                $locked = P2POrder::query()->lockForUpdate()->findOrFail($order->id);
                if ($locked->status !== OrderStatus::AwaitingVeryDeposit) {
                    return;
                }

                /** @var P2PAdvertisement $ad */
                $ad = P2PAdvertisement::query()->lockForUpdate()->findOrFail($locked->advertisement_id);
                $base = explode('.', (string) $locked->base_very_amount_wei, 2)[0];
                $avail = explode('.', (string) $ad->available_quantity_wei, 2)[0];
                $ad->available_quantity_wei = WeiAmount::fromWei($avail)->add(WeiAmount::fromWei($base))->toWei();
                if ($ad->status === 'paused') {
                    $ad->status = 'active';
                }
                $ad->save();

                $orderService->transition($locked, OrderStatus::Expired, self::class, null, 'Deposit deadline elapsed.');
            });
        }

        // Never auto-release on settlement deadline expiry; mark expired for dispute/refund review.
        $unpaidSettlement = P2POrder::query()
            ->where('status', OrderStatus::AwaitingSettlementPayment->value)
            ->whereNotNull('payment_deadline_at')
            ->where('payment_deadline_at', '<=', now())
            ->get();

        foreach ($unpaidSettlement as $order) {
            $orderService->transition($order, OrderStatus::Expired, self::class, null, 'Settlement payment deadline elapsed; awaiting refund/dispute review.');
        }
    }
}
