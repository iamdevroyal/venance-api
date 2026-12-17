<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\Escrow\Models\BlockchainTransaction;
use App\Domains\Escrow\Models\BlockchainTransactionEvent;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Services\P2POrderService;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EscrowDepositService
{
    public function __construct(
        private readonly BlockchainGatewayInterface $gateway,
        private readonly P2POrderService $orderService,
        private readonly LedgerService $ledgerService,
    ) {
    }

    public function submitHintAndVerify(P2POrder $order, User $seller, string $rawTxHash): EscrowDeposit
    {
        if ((int) $seller->id !== (int) $order->very_seller_id) {
            throw ValidationException::withMessages(['order' => ['Only the VERY seller can submit a deposit transaction hash.']]);
        }

        $txHash = strtolower(trim($rawTxHash));
        if (! preg_match('/^0x[0-9a-f]{64}$/', $txHash)) {
            throw ValidationException::withMessages(['tx_hash' => ['Provide a valid 66-character EVM transaction hash (0x...).']]);
        }

        return $this->verifyTransactionForOrder($txHash, $order, $seller);
    }

    public function verifyTransactionForOrder(
        string $rawTxHash,
        ?P2POrder $hintedOrder = null,
        ?User $submittedBy = null,
    ): EscrowDeposit {
        $txHash = strtolower(trim($rawTxHash));
        $network = BlockchainNetwork::query()
            ->where('chain_id', PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613)))
            ->firstOrFail();

        // Check uniqueness first: one tx_hash can NEVER credit two orders.
        $existingDeposit = EscrowDeposit::query()->where('tx_hash', $txHash)->first();
        if ($existingDeposit !== null && $hintedOrder !== null && $existingDeposit->order_id !== null && (int) $existingDeposit->order_id !== (int) $hintedOrder->id) {
            RiskAlert::query()->create([
                'user_id' => $submittedBy?->id,
                'order_id' => $hintedOrder->id,
                'escrow_deposit_id' => $existingDeposit->id,
                'alert_type' => 'duplicate_tx_hash_attempt',
                'severity' => 'high',
                'status' => 'open',
                'details' => ['tx_hash' => $txHash, 'allocated_order_id' => $existingDeposit->order_id],
            ]);

            throw ValidationException::withMessages([
                'tx_hash' => ['This transaction hash is already allocated to another order.'],
            ]);
        }

        $chainTx = $this->gateway->getTransactionDetails($txHash);
        $escrowAddress = strtolower((string) ($hintedOrder?->escrow_address ?: PlatformSettingsCatalog::activeEscrowAddress()));

        if ($chainTx === null) {
            // Mempool / not yet indexed: record hint as confirming if order is awaiting deposit, never fund.
            return DB::transaction(function () use ($txHash, $hintedOrder, $submittedBy, $escrowAddress): EscrowDeposit {
                if ($hintedOrder !== null && $hintedOrder->status === OrderStatus::AwaitingVeryDeposit) {
                    $this->orderService->transition($hintedOrder, OrderStatus::DepositSubmitted, User::class, $submittedBy?->id, 'Transaction hash hint submitted.');
                    $this->orderService->transition($hintedOrder, OrderStatus::AwaitingChainConfirmation, User::class, $submittedBy?->id, 'Awaiting VeryChain transaction inclusion.');
                }

                return EscrowDeposit::query()->updateOrCreate(
                    ['tx_hash' => $txHash],
                    [
                        'order_id' => $hintedOrder?->id,
                        'from_address' => $hintedOrder?->seller_linked_address ?? '0x0000000000000000000000000000000000000000',
                        'to_address' => $escrowAddress,
                        'amount_wei' => '0',
                        'status' => 'submitted',
                        'submitted_by_user_id' => $submittedBy?->id,
                    ],
                );
            });
        }

        $bt = BlockchainTransaction::query()->updateOrCreate(
            ['tx_hash' => $chainTx->txHash],
            [
                'network_id' => $network->id,
                'from_address' => $chainTx->fromAddress,
                'to_address' => $chainTx->toAddress,
                'value_wei' => $chainTx->value->toWei(),
                'block_number' => $chainTx->blockNumber,
                'block_hash' => $chainTx->blockHash,
                'receipt_status' => $chainTx->receiptSucceeded,
                'confirmations' => $chainTx->confirmations,
                'rpc_provider' => $chainTx->provider,
                'first_seen_at' => now(),
                'verified_at' => $chainTx->receiptSucceeded === true ? now() : null,
            ],
        );

        BlockchainTransactionEvent::query()->create([
            'blockchain_transaction_id' => $bt->id,
            'event_type' => 'rpc_observed',
            'block_number' => $chainTx->blockNumber,
            'block_hash' => $chainTx->blockHash,
            'details' => [
                'confirmations' => $chainTx->confirmations,
                'receipt_succeeded' => $chainTx->receiptSucceeded,
            ],
            'observed_at' => now(),
        ]);

        // Determine matching order if discovery didn't pass a hint.
        $order = $hintedOrder ?? $this->findUniqueCandidateOrder($chainTx->fromAddress, $chainTx->value);

        // Validate deterministic attribution & chain execution rules.
        $exceptionReason = $this->evaluateExceptionReason($chainTx->toAddress, $escrowAddress, $chainTx->fromAddress, $chainTx->value, $chainTx->receiptSucceeded, $order);

        if ($exceptionReason !== null) {
            return $this->routeToExceptionQueue(
                txHash: $chainTx->txHash,
                bt: $bt,
                fromAddress: $chainTx->fromAddress,
                toAddress: $chainTx->toAddress ?? $escrowAddress,
                amountWei: $chainTx->value->toWei(),
                reason: $exceptionReason,
                order: $order,
                submittedBy: $submittedBy,
            );
        }

        /** @var P2POrder $order */
        $requiredConfirmations = max(1, PlatformSettingsCatalog::int('verychain_confirmations_required', (int) config('verychain.confirmations_required', 12)));

        if ($chainTx->blockNumber === null || $chainTx->confirmations < $requiredConfirmations) {
            return DB::transaction(function () use ($order, $chainTx, $bt, $submittedBy): EscrowDeposit {
                /** @var P2POrder $locked */
                $locked = P2POrder::query()->lockForUpdate()->findOrFail($order->id);
                if ($locked->status === OrderStatus::AwaitingVeryDeposit) {
                    $this->orderService->transition($locked, OrderStatus::DepositSubmitted, User::class, $submittedBy?->id);
                    $this->orderService->transition($locked, OrderStatus::AwaitingChainConfirmation, User::class, $submittedBy?->id, "Confirmations {$chainTx->confirmations} below threshold.");
                } elseif ($locked->status === OrderStatus::DepositSubmitted) {
                    $this->orderService->transition($locked, OrderStatus::AwaitingChainConfirmation, User::class, $submittedBy?->id);
                }

                return EscrowDeposit::query()->updateOrCreate(
                    ['tx_hash' => $chainTx->txHash],
                    [
                        'order_id' => $locked->id,
                        'blockchain_transaction_id' => $bt->id,
                        'from_address' => $chainTx->fromAddress,
                        'to_address' => (string) $chainTx->toAddress,
                        'amount_wei' => $chainTx->value->toWei(),
                        'status' => 'confirming',
                        'submitted_by_user_id' => $submittedBy?->id,
                    ],
                );
            });
        }

        // Reorg check: verify the canonical block hash at blockNumber still matches receipt blockHash.
        $canonicalBlockHash = $this->gateway->getBlockHash($chainTx->blockNumber);
        if ($canonicalBlockHash !== null && $chainTx->blockHash !== null && $canonicalBlockHash !== $chainTx->blockHash) {
            BlockchainTransactionEvent::query()->create([
                'blockchain_transaction_id' => $bt->id,
                'event_type' => 'reorg_detected',
                'block_number' => $chainTx->blockNumber,
                'block_hash' => $canonicalBlockHash,
                'details' => ['expected_block_hash' => $chainTx->blockHash],
                'observed_at' => now(),
            ]);

            return $this->routeToExceptionQueue(
                txHash: $chainTx->txHash,
                bt: $bt,
                fromAddress: $chainTx->fromAddress,
                toAddress: (string) $chainTx->toAddress,
                amountWei: $chainTx->value->toWei(),
                reason: 'chain_reorg_detected',
                order: $order,
                submittedBy: $submittedBy,
            );
        }

        return DB::transaction(function () use ($order, $chainTx, $bt, $submittedBy): EscrowDeposit {
            /** @var P2POrder $locked */
            $locked = P2POrder::query()->lockForUpdate()->findOrFail($order->id);

            $deposit = EscrowDeposit::query()->updateOrCreate(
                ['tx_hash' => $chainTx->txHash],
                [
                    'order_id' => $locked->id,
                    'blockchain_transaction_id' => $bt->id,
                    'from_address' => $chainTx->fromAddress,
                    'to_address' => (string) $chainTx->toAddress,
                    'amount_wei' => $chainTx->value->toWei(),
                    'status' => 'confirmed',
                    'exception_reason' => null,
                    'submitted_by_user_id' => $submittedBy?->id,
                    'confirmed_at' => now(),
                ],
            );

            if ($locked->status === OrderStatus::AwaitingVeryDeposit) {
                $this->orderService->transition($locked, OrderStatus::DepositSubmitted, User::class, $submittedBy?->id);
                $locked->refresh();
            }
            if ($locked->status === OrderStatus::DepositSubmitted) {
                $this->orderService->transition($locked, OrderStatus::AwaitingChainConfirmation, User::class, $submittedBy?->id);
                $locked->refresh();
            }
            if ($locked->status === OrderStatus::AwaitingChainConfirmation) {
                $this->orderService->transition(
                    $locked,
                    OrderStatus::EscrowFunded,
                    BlockchainTransaction::class,
                    $bt->id,
                    "Verified {$chainTx->confirmations} confirmations on VeryChain.",
                    ['tx_hash' => $chainTx->txHash, 'block_number' => $chainTx->blockNumber],
                );
                $locked->refresh();
                $this->orderService->transition(
                    $locked,
                    OrderStatus::AwaitingSettlementPayment,
                    BlockchainTransaction::class,
                    $bt->id,
                    'Escrow finality met; NGN settlement payment instructions unlocked.',
                );
            }

            $this->ledgerService->postJournal(
                idempotencyKey: "escrow_deposit:{$chainTx->txHash}",
                description: "Escrow deposit confirmed for order {$locked->reference}",
                lines: [
                    new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Debit, AssetCode::VERY, $chainTx->value->toWei()),
                    new LedgerPostingLine('escrow_liability_open_orders', EntryDirection::Credit, AssetCode::VERY, $chainTx->value->toWei()),
                ],
                referenceType: P2POrder::class,
                referenceId: (string) $locked->id,
            );

            return $deposit;
        });
    }

    private function evaluateExceptionReason(
        ?string $toAddress,
        string $escrowAddress,
        string $fromAddress,
        WeiAmount $value,
        ?bool $receiptSucceeded,
        ?P2POrder $order,
    ): ?string {
        if ($receiptSucceeded === false) {
            return 'failed_onchain_receipt';
        }
        if ($toAddress === null || strtolower($toAddress) !== strtolower($escrowAddress)) {
            return 'wrong_recipient';
        }
        if ($order === null) {
            return 'unmatched_deposit';
        }
        if (strtolower($fromAddress) !== strtolower($order->seller_linked_address)) {
            return 'unexpected_sender_or_hijack_attempt';
        }
        $expected = WeiAmount::fromWei($this->normalizeInt((string) $order->expected_deposit_wei));
        if (! $value->equals($expected)) {
            return $value->lt($expected) ? 'short_deposit' : 'overpayment_deposit';
        }
        if (
            in_array($order->status, [OrderStatus::Expired, OrderStatus::Cancelled], true) ||
            ($order->status === OrderStatus::AwaitingVeryDeposit && $order->deposit_deadline_at->isPast())
        ) {
            return 'late_deposit_after_deadline';
        }

        return null;
    }

    private function routeToExceptionQueue(
        string $txHash,
        BlockchainTransaction $bt,
        string $fromAddress,
        string $toAddress,
        string $amountWei,
        string $reason,
        ?P2POrder $order,
        ?User $submittedBy,
    ): EscrowDeposit {
        return DB::transaction(function () use ($txHash, $bt, $fromAddress, $toAddress, $amountWei, $reason, $order, $submittedBy): EscrowDeposit {
            // Never bind an unmatched/hijacked deposit as owned by an order when sender doesn't match.
            $linkedOrderId = in_array($reason, ['unexpected_sender_or_hijack_attempt', 'wrong_recipient', 'unmatched_deposit'], true)
                ? null
                : $order?->id;

            $deposit = EscrowDeposit::query()->updateOrCreate(
                ['tx_hash' => $txHash],
                [
                    'order_id' => $linkedOrderId,
                    'blockchain_transaction_id' => $bt->id,
                    'from_address' => $fromAddress,
                    'to_address' => $toAddress,
                    'amount_wei' => $amountWei,
                    'status' => 'exception',
                    'exception_reason' => $reason,
                    'submitted_by_user_id' => $submittedBy?->id,
                ],
            );

            RiskAlert::query()->create([
                'user_id' => $submittedBy?->id ?? $order?->very_seller_id,
                'order_id' => $order?->id,
                'escrow_deposit_id' => $deposit->id,
                'alert_type' => $reason,
                'severity' => in_array($reason, ['unexpected_sender_or_hijack_attempt', 'chain_reorg_detected'], true) ? 'high' : 'medium',
                'status' => 'open',
                'details' => [
                    'tx_hash' => $txHash,
                    'from' => $fromAddress,
                    'to' => $toAddress,
                    'amount_wei' => $amountWei,
                ],
            ]);

            return $deposit;
        });
    }

    private function findUniqueCandidateOrder(string $fromAddress, WeiAmount $value): ?P2POrder
    {
        $candidates = P2POrder::query()
            ->where('seller_linked_address', strtolower($fromAddress))
            ->where('expected_deposit_wei', $value->toWei())
            ->whereIn('status', [
                OrderStatus::AwaitingVeryDeposit->value,
                OrderStatus::DepositSubmitted->value,
                OrderStatus::AwaitingChainConfirmation->value,
            ])
            ->get();

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
