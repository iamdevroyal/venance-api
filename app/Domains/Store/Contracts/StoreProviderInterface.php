<?php

declare(strict_types=1);

namespace App\Domains\Store\Contracts;

use App\Domains\Store\DTOs\ProviderPurchaseResult;
use App\Domains\Store\DTOs\StoreAvailabilityResult;
use App\Domains\Store\Models\ProviderTransaction;
use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Models\StoreProduct;

interface StoreProviderInterface
{
    public function checkAvailability(StoreProduct $product, int $denominationKobo): StoreAvailabilityResult;

    public function purchase(StoreOrder $order, StoreProduct $product, string $requestReference): ProviderPurchaseResult;

    public function queryTransaction(ProviderTransaction $transaction, StoreOrder $order): ProviderPurchaseResult;
}
