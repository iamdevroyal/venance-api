<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\Escrow\Contracts\EscrowSignerInterface;
use App\Domains\Escrow\Jobs\BroadcastEscrowRefundJob;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Models\EscrowRefund;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class EscrowRefundService
{
    public function __construct(
        private readonly EscrowSignerInterface $signer,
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
                ? WeiAmount::fromWei((string) config('venance.p2p.refund_gas_deduction_wei', '0'))
                : WeiAmount::zero();

            $refundAmount = $gross->gt($gasDeduction) ? $gross->sub($gasDeduction) : $gross;
            $actualGasDeducted = $gross->gt($gasDeduction) ? $gasDeduction : WeiAmount::zero();

            $escrowConfig = EscrowWalletConfiguration::query()->where('is_active', true)->first();
            $threshold = WeiAmount::fromWei($this->normalizeInt($escrowConfig?->high_value_threshold_wei ?? (string) config('venance.escrow.high_value_threshold_wei')));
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

    public function approveHighValueRefund(EscrowRefund $refund, StaffUser $approver): EscrowRefund
    {
        $updated = DB::transaction(function () use ($refund, $approver): EscrowRefund {
            /** @var EscrowRefund $lockedRefund */
            $lockedRefund = EscrowRefund::query()->lockForUpdate()->findOrFail($refund->id);
            if (in_array($lockedRefund->status, ['confirmed', 'broadcasting', 'pending'], true)) {
                return $lockedRefund;
            }
            if ((int) $lockedRefund->initiated_by_staff_id === (int) $approver->id) {
                throw ValidationException::withMessages(['refund' => ['Dual approval requires a second distinct staff member.']]);
            }

            $lockedRefund->approved_by_staff_id = $approver->id;
            $lockedRefund->approved_at = now();
            $lockedRefund->status = 'pending';
            $lockedRefund->save();

            DB::afterCommit(static fn () => BroadcastEscrowRefundJob::dispatch($lockedRefund->id));

            return $lockedRefund;
        });

        return $updated->fresh();
    }

    /**
     * Outbox worker execution: signs and broadcasts refund OUTSIDE any DB transaction or lock.
     */
    public function broadcastPreparedRefund(int $refundId): EscrowRefund
    {
        $claimed = DB::transaction(function () use ($refundId): ?EscrowRefund {
            /** @var EscrowRefund $locked */
            $locked = EscrowRefund::query()->lockForUpdate()->findOrFail($refundId);
            if ($locked->status !== 'pending') {
                return null;
            }
            $locked->status = 'broadcasting';
            $locked->save();

            return $locked;
        });

        if ($claimed === null) {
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

        return DB::transaction(function () use ($claimed, $txHash, $amount, $gasDeducted, $gross, $actorId): EscrowRefund {
            /** @var EscrowRefund $lockedRefund */
            $lockedRefund = EscrowRefund::query()->lockForUpdate()->findOrFail($claimed->id);
            /** @var EscrowDeposit $deposit */
            $deposit = EscrowDeposit::query()->lockForUpdate()->findOrFail($lockedRefund->escrow_deposit_id);

            $lockedRefund->tx_hash = $txHash;
            $lockedRefund->status = 'confirmed';
            $lockedRefund->confirmed_at = now();
            $lockedRefund->save();

            $deposit->status = 'refunded';
            $deposit->reviewed_by_staff_id = $actorId ?: null;
            $deposit->resolution_notes = $lockedRefund->reason;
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
                action: 'escrow_refund.completed',
                targetType: EscrowRefund::class,
                targetId: $lockedRefund->id,
                reason: $lockedRefund->reason,
                afterState: ['tx_hash' => $lockedRefund->tx_hash, 'amount_wei' => $amount->toWei()],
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
