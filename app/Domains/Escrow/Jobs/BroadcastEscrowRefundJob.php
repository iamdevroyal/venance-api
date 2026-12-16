<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Jobs;

use App\Domains\Escrow\Services\EscrowRefundService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class BroadcastEscrowRefundJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $refundId,
    ) {
    }

    public function uniqueId(): string
    {
        return "escrow-refund-{$this->refundId}";
    }

    public function handle(EscrowRefundService $refundService): void
    {
        $refundService->broadcastPreparedRefund($this->refundId);
    }
}
