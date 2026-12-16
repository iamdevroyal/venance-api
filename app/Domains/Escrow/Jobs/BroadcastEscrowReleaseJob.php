<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Jobs;

use App\Domains\Escrow\Services\EscrowReleaseService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class BroadcastEscrowReleaseJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $releaseId,
    ) {
    }

    public function uniqueId(): string
    {
        return "escrow-release-{$this->releaseId}";
    }

    public function handle(EscrowReleaseService $releaseService): void
    {
        $releaseService->broadcastPreparedRelease($this->releaseId);
    }
}
