<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Jobs;

use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Services\EscrowDepositService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifyConfirmingDepositsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function handle(EscrowDepositService $depositService): void
    {
        $pending = EscrowDeposit::query()
            ->whereIn('status', ['submitted', 'confirming'])
            ->with('order')
            ->orderBy('id')
            ->limit(100)
            ->get();

        foreach ($pending as $deposit) {
            $depositService->verifyTransactionForOrder($deposit->tx_hash, $deposit->order);
        }
    }
}
