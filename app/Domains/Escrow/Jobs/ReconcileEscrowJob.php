<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Jobs;

use App\Domains\Escrow\Services\EscrowReconciliationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileEscrowJob implements ShouldQueue
{
    use Queueable;

    public function handle(EscrowReconciliationService $reconciliation): void
    {
        $reconciliation->reconcile();
    }
}
