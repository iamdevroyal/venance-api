<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\Escrow\Contracts\EscrowSignerInterface;
use App\Domains\Escrow\Jobs\BroadcastEscrowRefundJob;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Models\EscrowRefund;
use App\Domains\Escrow\Models\EscrowRelease;
use App\Domains\Escrow\Models\EscrowWalletConfiguration;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Services\P2POrderService;
use App\Domains\RiskCompliance\Models\RiskAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class EscrowRefundService
{
    public function __construct(
        private readonly EscrowSignerInterface $signer,
        private readonly BlockchainGatewayInterface $gateway,
        private readonly LedgerService $ledgerService,
        private readonly P2POrderService $orderService,
        private readonly AdminAuditService $audit,
    ) {
    }

    public function initiateAndExecuteRefund(
        EscrowDeposit $deposit,
        StaffUser $staff,
        string $reason,
        string $idempotencyKey,
        bool $deductRefundGas = false,
    ): EscrowRefund {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw ValidationException::withMessages(['escrow' => ['Escrow refunds are halted while emergency pause is active.']]);
        }

        $refund = DB::transaction(function () use ($deposit, $staff, $reason, $idempotencyKey, $deductRefundGas): EscrowRefund {
            $existing = EscrowRefund::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $existing;
            }

            /** @var EscrowDeposit $lockedDeposit */
            $lockedDeposit = EscrowDeposit::query()->lockForUpdate()->findOrFail($deposit->id);
            if ($lockedDeposit->status === 'refunded') {
                throw ValidationException::withMessages(['deposit' => ['Deposit has already been refunded.']]);
            }

            $gross = WeiAmount::fromWei($this->normalizeInt((string) $lockedDeposit->amount_wei));
            $gasDeduction = $deductRefundGas
                ? WeiAmount::fromWei(PlatformSettingsCatalog::string('p2p_refund_gas_deduction_wei', (string) config('venance.p2p.refund_gas_deduction_wei', '0')))
                : WeiAmount::zero();

            $refundAmount = $gross->gt($gasDeduction) ? $gross->sub($gasDeduction) : $gross;
            $actualGasDeducted = $gross->gt($gasDeduction) ? $gasDeduction : WeiAmount::zero();

            $escrowConfig = EscrowWalletConfiguration::query()->where('is_active', true)->first();
            $threshold = WeiAmount::fromWei($this->normalizeInt(
                $escrowConfig?->high_value_threshold_wei ?? PlatformSettingsCatalog::string('escrow_high_value_threshold_wei', (string) config('venance.escrow.high_value_threshold_wei')),
            ));
            $requiresDual = $gross->gte($threshold);

            $created = EscrowRefund::query()->create([
                'order_id' => $lockedDeposit->order_id,
                'escrow_deposit_id' => $lockedDeposit->id,
                'idempotency_key' => $idempotencyKey,
                'destination_address' => $lockedDeposit->from_address,
                'amount_wei' => $refundAmount->toWei(),
                'gas_deducted_wei' => $actualGasDeducted->toWei(),
                'status' => $requiresDual ? 'approval_required' : 'pending',
                'reason' => $reason,
                'requires_dual_approval' => $requiresDual,
                'initiated_by_staff_id' => $staff->id,
            ]);

            if ($lockedDeposit->order_id !== null) {
                /** @var P2POrder $order */
                $order = P2POrder::query()->lockForUpdate()->findOrFail($lockedDeposit->order_id);
                if ($order->status !== OrderStatus::RefundPending && $order->status->canTransitionTo(OrderStatus::RefundPending)) {
                    $this->orderService->transition($order, OrderStatus::RefundPending, StaffUser::class, (int) $staff->id, $reason);
                }
            }

            if ($requiresDual) {
                $this->audit->record(
                    actorType: StaffUser::class,
                    actorId: (int) $staff->id,
                    action: 'escrow_refund.dual_approval_required',
                    targetType: EscrowRefund::class,
                    targetId: $created->id,
                    reason: $reason,
                );
            } else {
                DB::afterCommit(static fn () => BroadcastEscrowRefundJob::dispatch($created->id));
            }

            return $created;
        });

        return $refund->fresh();
    }

    public function approveHighValueRefund(EscrowRefund $refund, StaffUser $approver, ?Request $request = null): EscrowRefund
    {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw ValidationException::withMessages(['escrow' => ['Escrow refunds are halted while emergency pause is active.']]);
        }

        $updated = DB::transaction(function () use ($refund, $approver, $request): EscrowRefund {
            /** @var EscrowRefund $lockedRefund */
            $lockedRefund = EscrowRefund::query()->lockForUpdate()->findOrFail($refund->id);
            if (in_array($lockedRefund->status, ['confirmed', 'broadcasting', 'pending', 'awaiting_manual_payout'], true)) {
                return $lockedRefund;
            }
            if ($lockedRefund->status !== 'approval_required') {
                throw ValidationException::withMessages(['refund' => ['Refund is not awaiting dual approval.']]);
            }
            if ((int) $lockedRefund->initiated_by_staff_id === (int) $approver->id) {
                throw ValidationException::withMessages(['refund' => ['Dual approval requires a second distinct staff member.']]);
            }

            $before = ['status' => $lockedRefund->status, 'approved_by_staff_id' => $lockedRefund->approved_by_staff_id];
            $lockedRefund->approved_by_staff_id = $approver->id;
            $lockedRefund->approved_at = now();
            $lockedRefund->status = 'pending';
            $lockedRefund->save();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $approver->id,
                action: 'escrow_refund.approved',
                targetType: EscrowRefund::class,
                targetId: $lockedRefund->id,
                beforeState: $before,
                afterState: ['status' => $lockedRefund->status, 'approved_by_staff_id' => $approver->id],
                request: $request,
            );

            DB::afterCommit(static fn () => BroadcastEscrowRefundJob::dispatch($lockedRefund->id));

            return $lockedRefund;
        });

        return $updated->fresh();
    }

    /**
     * Outbox worker execution: signs and broadcasts refund OUTSIDE any DB transaction or lock,
     * or moves to awaiting_manual_payout when operator-signed payout mode is active.
     */
    public function broadcastPreparedRefund(int $refundId): EscrowRefund
    {
        $claimed = DB::transaction(function () use ($refundId): ?EscrowRefund {
            /** @var EscrowRefund $locked */
            $locked = EscrowRefund::query()->lockForUpdate()->findOrFail($refundId);
            if ($locked->status !== 'pending') {
                return null;
            }

            if ($this->shouldUseManualPayout()) {
                $locked->status = 'awaiting_manual_payout';
                $locked->save();

                return $locked;
            }

            $locked->status = 'broadcasting';
            $locked->save();

            return $locked;
        });

        if ($claimed === null || $claimed->status === 'awaiting_manual_payout') {
            return EscrowRefund::query()->findOrFail($refundId);
        }

        $amount = WeiAmount::fromWei($this->normalizeInt((string) $claimed->amount_wei));
        $gasDeducted = WeiAmount::fromWei($this->normalizeInt((string) $claimed->gas_deducted_wei));
        $gross = $amount->add($gasDeducted);

        try {
            $result = $this->signer->sendNativeVery(
                destinationAddress: $claimed->destination_address,
                amount: $amount,
                idempotencyKey: $claimed->idempotency_key,
            );
        } catch (Throwable $e) {
            DB::transaction(function () use ($claimed, $e): void {
                $locked = EscrowRefund::query()->lockForUpdate()->findOrFail($claimed->id);
                $locked->status = 'failed';
                $locked->save();

                RiskAlert::query()->create([
                    'order_id' => $locked->order_id,
                    'escrow_deposit_id' => $locked->escrow_deposit_id,
                    'alert_type' => 'escrow_refund_broadcast_failed',
                    'severity' => 'critical',
                    'status' => 'open',
                    'details' => ['refund_id' => $locked->id, 'error' => substr($e->getMessage(), 0, 200)],
                ]);
            });

            throw $e;
        }

        $txHash = strtolower($result['tx_hash']);
        $actorId = (int) ($claimed->approved_by_staff_id ?? $claimed->initiated_by_staff_id);

        return $this->finalizeConfirmedRefund(
            refundId: $claimed->id,
            txHash: $txHash,
            amount: $amount,
            gasDeducted: $gasDeducted,
            gross: $gross,
            actorId: $actorId,
            auditAction: 'escrow_refund.completed',
        );
    }

    /**
     * Option 2 (D1): Operator-signed manual refund workflow verified on VeryChain JSON-RPC.
     */
    public function recordManualRefund(
        EscrowRefund $refund,
        StaffUser $operator,
        string $rawTxHash,
        string $notes,
        ?Request $request = null,
    ): EscrowRefund {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw ValidationException::withMessages(['escrow' => ['Escrow refunds are halted while emergency pause is active.']]);
        }

        $txHash = strtolower(trim($rawTxHash));
        if (! preg_match('/^0x[0-9a-f]{64}$/', $txHash)) {
            throw ValidationException::withMessages(['tx_hash' => ['Provide a valid 66-character VeryChain tx hash (0x...).']]);
        }

        $fresh = EscrowRefund::query()->with('order')->findOrFail($refund->id);
        if ($fresh->status === 'confirmed' && strtolower((string) $fresh->tx_hash) === $txHash) {
            return $fresh;
        }

        if ($fresh->status === 'approval_required') {
            throw ValidationException::withMessages(['refund' => ['High-value refund must pass dual approval before manual settlement.']]);
        }

        if (! in_array($fresh->status, ['awaiting_manual_payout', 'failed', 'pending'], true)) {
            throw ValidationException::withMessages(['refund' => ["Refund in status {$fresh->status} cannot be manually settled."]]);
        }

        $duplicate = EscrowRefund::query()->where('tx_hash', $txHash)->where('id', '!=', $fresh->id)->exists()
            || EscrowRelease::query()->where('tx_hash', $txHash)->exists()
            || EscrowDeposit::query()->where('tx_hash', $txHash)->exists();

        if ($duplicate) {
            throw ValidationException::withMessages(['tx_hash' => ['Transaction hash is already recorded on another escrow operation.']]);
        }

        $chainTx = $this->gateway->getTransactionDetails($txHash);
        $expectedChainId = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613));

        if ($chainTx === null || $chainTx->chainId !== $expectedChainId || $chainTx->receiptSucceeded !== true || $chainTx->confirmations < 1) {
            throw ValidationException::withMessages([
                'tx_hash' => ['Refund transaction not found or not yet confirmed succeeded on VeryChain JSON-RPC.'],
            ]);
        }

        $expectedFrom = strtolower((string) ($fresh->order?->escrow_address ?: PlatformSettingsCatalog::activeEscrowAddress()));
        if (strtolower($chainTx->fromAddress) !== $expectedFrom) {
            throw ValidationException::withMessages([
                'tx_hash' => ["Transaction sender ({$chainTx->fromAddress}) does not match shared escrow wallet ({$expectedFrom})."],
            ]);
        }

        if (strtolower((string) ($chainTx->toAddress ?? '')) !== strtolower($fresh->destination_address)) {
            throw ValidationException::withMessages([
                'tx_hash' => ['Transaction recipient does not match original sender refund address.'],
            ]);
        }

        $amount = WeiAmount::fromWei($this->normalizeInt((string) $fresh->amount_wei));
        if (bccomp($chainTx->value->toWei(), $amount->toWei(), 0) !== 0) {
            throw ValidationException::withMessages([
                'tx_hash' => ["Transaction value ({$chainTx->value->toWei()} wei) does not match net refund amount ({$amount->toWei()} wei)."],
            ]);
        }

        $gasDeducted = WeiAmount::fromWei($this->normalizeInt((string) $fresh->gas_deducted_wei));
        $gross = $amount->add($gasDeducted);

        return $this->finalizeConfirmedRefund(
            refundId: $fresh->id,
            txHash: $txHash,
            amount: $amount,
            gasDeducted: $gasDeducted,
            gross: $gross,
            actorId: (int) $operator->id,
            auditAction: 'escrow_refund.manual_settled',
            notes: trim($notes),
            request: $request,
        );
    }

    private function shouldUseManualPayout(): bool
    {
        return $this->signer instanceof DisabledDevEscrowSigner
            || PlatformSettingsCatalog::signerMode(true) === 'manual';
    }

    private function finalizeConfirmedRefund(
        int $refundId,
        string $txHash,
        WeiAmount $amount,
        WeiAmount $gasDeducted,
        WeiAmount $gross,
        int $actorId,
        string $auditAction,
        ?string $notes = null,
        ?Request $request = null,
    ): EscrowRefund {
        return DB::transaction(function () use ($refundId, $txHash, $amount, $gasDeducted, $gross, $actorId, $auditAction, $notes, $request): EscrowRefund {
            /** @var EscrowRefund $lockedRefund */
            $lockedRefund = EscrowRefund::query()->lockForUpdate()->findOrFail($refundId);
            if ($lockedRefund->status === 'confirmed') {
                return $lockedRefund;
            }

            /** @var EscrowDeposit $deposit */
            $deposit = EscrowDeposit::query()->lockForUpdate()->findOrFail($lockedRefund->escrow_deposit_id);

            $lockedRefund->tx_hash = $txHash;
            $lockedRefund->status = 'confirmed';
            $lockedRefund->confirmed_at = now();
            $lockedRefund->save();

            $deposit->status = 'refunded';
            $deposit->reviewed_by_staff_id = $actorId ?: null;
            $deposit->resolution_notes = $notes ?: $lockedRefund->reason;
            $deposit->save();

            if ($lockedRefund->order_id !== null) {
                /** @var P2POrder $order */
                $order = P2POrder::query()->lockForUpdate()->findOrFail($lockedRefund->order_id);
                if ($order->status === OrderStatus::RefundPending) {
                    $this->orderService->transition(
                        $order,
                        OrderStatus::Refunded,
                        StaffUser::class,
                        $actorId ?: null,
                        $lockedRefund->reason,
                        ['refund_tx_hash' => $lockedRefund->tx_hash],
                    );
                }

                // Clear full gross liability if deposit had previously been credited to open order liabilities.
                if ($deposit->confirmed_at !== null) {
                    $lines = [
                        new LedgerPostingLine('escrow_liability_open_orders', EntryDirection::Debit, AssetCode::VERY, $gross->toWei()),
                        new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Credit, AssetCode::VERY, $amount->toWei()),
                    ];
                    if ($gasDeducted->isPositive()) {
                        $lines[] = new LedgerPostingLine('platform_fee_revenue', EntryDirection::Credit, AssetCode::VERY, $gasDeducted->toWei());
                    }

                    $this->ledgerService->postJournal(
                        idempotencyKey: "escrow_refund:{$lockedRefund->id}",
                        description: "Escrow refunded to {$lockedRefund->destination_address} for order {$order->reference}",
                        lines: $lines,
                        referenceType: EscrowRefund::class,
                        referenceId: (string) $lockedRefund->id,
                        postedByType: StaffUser::class,
                        postedById: $actorId ?: null,
                    );
                }
            }

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: $actorId ?: null,
                action: $auditAction,
                targetType: EscrowRefund::class,
                targetId: $lockedRefund->id,
                reason: $notes ?: $lockedRefund->reason,
                afterState: ['tx_hash' => $lockedRefund->tx_hash, 'amount_wei' => $amount->toWei()],
                request: $request,
            );

            return $lockedRefund;
        });
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
