<?php

declare(strict_types=1);

namespace App\Domains\Swaps\Jobs;

use App\Domains\Swaps\Services\SwapService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ExpireSwapQuotesJob implements ShouldQueue
{
    use Queueable;

    public function handle(SwapService $swapService): void
    {
        $swapService->releaseExpiredQuotes();
    }
}
