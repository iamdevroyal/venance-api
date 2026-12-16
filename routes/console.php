<?php

use App\Domains\Escrow\Jobs\ReconcileEscrowJob;
use App\Domains\Escrow\Jobs\ScanEscrowDepositsJob;
use App\Domains\Escrow\Jobs\VerifyConfirmingDepositsJob;
use App\Domains\EarnLending\Jobs\MonitorCollateralHealthJob;
use App\Domains\MarketData\Services\MarketDataService;
use App\Domains\P2PMarketplace\Jobs\ExpireStaleOrdersJob;
use App\Domains\Store\Jobs\ReconcileStoreOrdersJob;
use App\Domains\Swaps\Jobs\ExpireSwapQuotesJob;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new VerifyConfirmingDepositsJob())
    ->everyThirtySeconds()
    ->withoutOverlapping();

Schedule::job(new ScanEscrowDepositsJob())
    ->everyMinute()
    ->withoutOverlapping();

Schedule::job(new ExpireStaleOrdersJob())
    ->everyMinute()
    ->withoutOverlapping();

Schedule::job(new ExpireSwapQuotesJob())
    ->everyMinute()
    ->withoutOverlapping();

Schedule::job(new ReconcileStoreOrdersJob())
    ->everyMinute()
    ->withoutOverlapping();

Schedule::job(new MonitorCollateralHealthJob())
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::call(function (MarketDataService $marketData): void {
    $marketData->invalidateAndRefresh();
})
    ->name('market-data-refresh')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::job(new ReconcileEscrowJob())
    ->dailyAt('01:00')
    ->withoutOverlapping();
