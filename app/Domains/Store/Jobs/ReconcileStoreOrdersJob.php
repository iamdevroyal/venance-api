<?php

declare(strict_types=1);

namespace App\Domains\Store\Jobs;

use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Services\StoreOrderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileStoreOrdersJob implements ShouldQueue
{
    use Queueable;

    public function handle(StoreOrderService $storeService): void
    {
        $storeService->expireUnpaidOrders();

        $processing = StoreOrder::query()
            ->where('status', 'processing')
            ->get();

        foreach ($processing as $order) {
            $storeService->reconcileTimeoutTransaction($order);
        }
    }
}
