<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Jobs;

use App\Domains\Escrow\Services\EscrowDiscoveryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ScanEscrowDepositsJob implements ShouldQueue
{
    use Queueable;

    public function handle(EscrowDiscoveryService $discovery): void
    {
        $discovery->scanSharedEscrowAddress();
    }
}
