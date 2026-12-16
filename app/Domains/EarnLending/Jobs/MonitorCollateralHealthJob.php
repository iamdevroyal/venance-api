<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Jobs;

use App\Domains\EarnLending\Services\CollateralLoanService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class MonitorCollateralHealthJob implements ShouldQueue
{
    use Queueable;

    public function handle(CollateralLoanService $loans): void
    {
        $loans->expireUnfundedCollateralAndEarn();
        $loans->evaluateCollateralHealth();
    }
}
