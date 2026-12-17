<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\ExplorerClientInterface;
use App\Domains\Escrow\Models\EscrowDeposit;

/**
 * Chain-monitor helper using VeryScan /api/v2/addresses/{escrow}/transactions with cursor
 * pagination to discover inbound deposits, then verifying every candidate via JSON-RPC.
 */
class EscrowDiscoveryService
{
    public const int MAX_PAGES_PER_RUN = 5;

    public function __construct(
        private readonly ExplorerClientInterface $explorer,
        private readonly EscrowDepositService $depositService,
    ) {
    }

    /**
     * @return array<int, EscrowDeposit>
     */
    public function scanSharedEscrowAddress(): array
    {
        $escrowAddress = PlatformSettingsCatalog::activeEscrowAddress();
        $cursor = null;
        $processed = [];

        for ($page = 0; $page < self::MAX_PAGES_PER_RUN; $page++) {
            $payload = $this->explorer->getAddressTransactions($escrowAddress, $cursor);
            $items = $payload['items'] ?? [];

            if (! is_array($items) || $items === []) {
                break;
            }

            $hitAlreadyFinalized = false;
            foreach ($items as $tx) {
                if (! is_array($tx) || ! isset($tx['hash']) || ! is_string($tx['hash'])) {
                    continue;
                }
                $toHash = strtolower((string) ($tx['to']['hash'] ?? ''));
                if ($toHash !== $escrowAddress) {
                    continue;
                }

                $txHash = strtolower($tx['hash']);
                $existing = EscrowDeposit::query()->where('tx_hash', $txHash)->first();
                if ($existing !== null && in_array($existing->status, ['confirmed', 'refunded'], true)) {
                    $hitAlreadyFinalized = true;
                    continue;
                }

                $processed[] = $this->depositService->verifyTransactionForOrder($txHash);
            }

            $nextParams = $payload['next_page_params'] ?? null;
            if ($hitAlreadyFinalized || ! is_array($nextParams) || $nextParams === []) {
                break;
            }

            $cursor = $nextParams;
        }

        return $processed;
    }
}
