<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\Escrow\Contracts\EscrowSignerInterface;
use App\Domains\Escrow\Jobs\BroadcastEscrowReleaseJob;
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
use App\Domains\MarketData\Models\MarketTrade;
use App\Domains\MarketData\Services\MarketDataService;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Services\P2POrderService;
use App\Domains\PaymentVerification\Models\PaymentRecord;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class EscrowReleaseService
{
    public function __construct(
        private readonly EscrowSignerInterface $signer,
        private readonly BlockchainGatewayInterface $gateway,
        private readonly LedgerService $ledgerService,
        private readonly P2POrderService $orderService,
        private readonly AdminAuditService $audit,
        private readonly MarketDataService $marketData,
    ) {
    }

    public function confirmPaymentAndRelease(
        P2POrder $order,
        string $actorType,
        int $actorId,
        string $idempotencyKey,
    ): EscrowRelease {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw ValidationException::withMessages([
                'escrow' => ['Escrow releases are halted while emergency pause is active.'],
            ]);
        }

        if ($actorType === User::class && $actorId !== (int) $order->very_seller_id) {
            throw ValidationException::withMessages([
                'order' => ['Only the VERY seller (NGN recipient) or an authorized dispute/finance officer can confirm NGN settlement.'],
            ]);
        }

        $release = DB::transaction(function () use ($order, $actorType, $actorId, $idempotencyKey): EscrowRelease {
            $existingByKey = EscrowRelease::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existingByKey !== null) {
                return $existingByKey;
            }

            /** @var P2POrder $locked */
            $locked = P2POrder::query()->lockForUpdate()->findOrFail($order->id);

            $existingByOrder = EscrowRelease::query()->where('order_id', $locked->id)->first();
            if ($existingByOrder !== null) {
                return $existingByOrder;
            }

            if (! in_array($locked->status, [OrderStatus::PaymentUnderVerification, OrderStatus::Disputed, OrderStatus::Escalated], true)) {
                throw ValidationException::withMessages([
                    'order' => ["Order cannot release escrow from status {$locked->status->value}."],
                ]);
            }

            $latestPayment = PaymentRecord::query()->where('order_id', $locked->id)->latest('id')->first();
            if ($latestPayment === null && $locked->status === OrderStatus::PaymentUnderVerification) {
                throw ValidationException::withMessages([
                    'order' => ['No NGN payment record exists for this order.'],
                ]);
            }

            if ($latestPayment !== null) {
                $latestPayment->status = 'verified';
                $latestPayment->verified_by_type = $actorType;
                $latestPayment->verified_by_id = $actorId;
                $latestPayment->verified_at = now();
                $latestPayment->save();
            }

            $gross = WeiAmount::fromWei($this->normalizeInt((string) $locked->expected_deposit_wei));
            $fee = WeiAmount::fromWei($this->normalizeInt((string) $locked->fee_wei));
            $net = $gross->sub($fee);

            $escrowConfig = EscrowWalletConfiguration::query()->where('is_active', true)->first();
            $threshold = WeiAmount::fromWei($this->normalizeInt(
                $escrowConfig?->high_value_threshold_wei ?? PlatformSettingsCatalog::string('escrow_high_value_threshold_wei', (string) config('venance.escrow.high_value_threshold_wei')),
            ));
            $requiresDual = $gross->gte($threshold);

            $created = EscrowRelease::query()->create([
                'order_id' => $locked->id,
                'idempotency_key' => $idempotencyKey,
                'destination_address' => $locked->buyer_destination_address,
                'gross_amount_wei' => $gross->toWei(),
                'fee_wei' => $fee->toWei(),
                'net_amount_wei' => $net->toWei(),
                'status' => $requiresDual ? 'approval_required' : 'pending',
                'requires_dual_approval' => $requiresDual,
                'initiated_by_type' => $actorType,
                'initiated_by_id' => $actorId,
            ]);

            $this->ledgerService->postJournal(
                idempotencyKey: "escrow_release_reserve:{$locked->id}",
                description: "Move open order liability to pending release for {$locked->reference}",
                lines: [
                    new LedgerPostingLine('escrow_liability_open_orders', EntryDirection::Debit, AssetCode::VERY, $gross->toWei()),
                    new LedgerPostingLine('escrow_pending_release_liability', EntryDirection::Credit, AssetCode::VERY, $gross->toWei()),
                ],
                referenceType: P2POrder::class,
                referenceId: (string) $locked->id,
                postedByType: $actorType,
                postedById: $actorId,
            );

            if ($requiresDual) {
                $this->audit->record(
                    actorType: $actorType,
                    actorId: $actorId,
                    action: 'escrow_release.dual_approval_required',
                    targetType: EscrowRelease::class,
                    targetId: $created->id,
                    afterState: ['gross_amount_wei' => $gross->toWei()],
                );
            } else {
                DB::afterCommit(static fn () => BroadcastEscrowReleaseJob::dispatch($created->id));
            }

            return $created;
        });

        return $release->fresh();
    }

    public function approveHighValueRelease(EscrowRelease $release, StaffUser $approver, ?Request $request = null): EscrowRelease
    {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw ValidationException::withMessages(['escrow' => ['Escrow releases are halted while emergency pause is active.']]);
        }

        $updated = DB::transaction(function () use ($release, $approver, $request): EscrowRelease {
            /** @var EscrowRelease $lockedRelease */
            $lockedRelease = EscrowRelease::query()->lockForUpdate()->findOrFail($release->id);

            if (in_array($lockedRelease->status, ['confirmed', 'broadcasting', 'pending', 'awaiting_manual_payout'], true)) {
                return $lockedRelease;
            }
            if ($lockedRelease->status !== 'approval_required') {
                throw ValidationException::withMessages(['release' => ['Release is not awaiting dual approval.']]);
            }
            if ($lockedRelease->initiated_by_type === StaffUser::class && (int) $lockedRelease->initiated_by_id === (int) $approver->id) {
                throw ValidationException::withMessages(['release' => ['Dual approval requires a different staff member than the initiator.']]);
            }

            $before = ['status' => $lockedRelease->status, 'approved_by_staff_id' => $lockedRelease->approved_by_staff_id];
            $lockedRelease->approved_by_staff_id = $approver->id;
            $lockedRelease->approved_at = now();
            $lockedRelease->status = 'pending';
            $lockedRelease->save();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $approver->id,
                action: 'escrow_release.approved',
                targetType: EscrowRelease::class,
                targetId: $lockedRelease->id,
                beforeState: $before,
                afterState: ['status' => $lockedRelease->status, 'approved_by_staff_id' => $approver->id],
                request: $request,
            );

            DB::afterCommit(static fn () => BroadcastEscrowReleaseJob::dispatch($lockedRelease->id));

            return $lockedRelease;
        });

        return $updated->fresh();
    }

    /**
     * Outbox worker execution: signs and broadcasts OUTSIDE any DB transaction or lock,
     * or moves to awaiting_manual_payout when operator-signed payout mode is active.
     */
    public function broadcastPreparedRelease(int $releaseId): EscrowRelease
    {
        $claimed = DB::transaction(function () use ($releaseId): ?EscrowRelease {
            /** @var EscrowRelease $locked */
            $locked = EscrowRelease::query()->lockForUpdate()->findOrFail($releaseId);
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
            return EscrowRelease::query()->findOrFail($releaseId);
        }

        $net = WeiAmount::fromWei($this->normalizeInt((string) $claimed->net_amount_wei));
        $fee = WeiAmount::fromWei($this->normalizeInt((string) $claimed->fee_wei));
        $gross = WeiAmount::fromWei($this->normalizeInt((string) $claimed->gross_amount_wei));

        try {
            // External signer call happens strictly outside DB transactions/locks.
            $broadcast = $this->signer->sendNativeVery(
                destinationAddress: $claimed->destination_address,
                amount: $net,
                idempotencyKey: $claimed->idempotency_key,
            );
        } catch (Throwable $e) {
            DB::transaction(function () use ($claimed, $e): void {
                $locked = EscrowRelease::query()->lockForUpdate()->findOrFail($claimed->id);
                $locked->status = 'failed';
                $locked->save();

                RiskAlert::query()->create([
                    'order_id' => $locked->order_id,
                    'alert_type' => 'escrow_release_broadcast_failed',
                    'severity' => 'critical',
                    'status' => 'open',
                    'details' => ['release_id' => $locked->id, 'error' => substr($e->getMessage(), 0, 200)],
                ]);
            });

            throw $e;
        }

        $gasWei = $this->normalizeInt((string) ($broadcast['gas_cost_wei'] ?? '0'));
        $txHash = strtolower($broadcast['tx_hash']);
        $actorType = $claimed->approved_by_staff_id ? StaffUser::class : $claimed->initiated_by_type;
        $actorId = $claimed->approved_by_staff_id ? (int) $claimed->approved_by_staff_id : (int) $claimed->initiated_by_id;

        return $this->finalizeConfirmedRelease(
            releaseId: $claimed->id,
            txHash: $txHash,
            gasWei: $gasWei,
            gross: $gross,
            net: $net,
            fee: $fee,
            actorType: $actorType,
            actorId: $actorId,
            auditAction: 'escrow_release.completed',
            reason: null,
        );
    }

    /**
     * Option 2 (D1): Operator-signed manual payout workflow verified on VeryChain JSON-RPC.
     */
    public function recordManualSettlement(
        EscrowRelease $release,
        StaffUser $operator,
        string $rawTxHash,
        string $notes,
        ?Request $request = null,
    ): EscrowRelease {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw ValidationException::withMessages(['escrow' => ['Escrow releases are halted while emergency pause is active.']]);
        }

        $txHash = strtolower(trim($rawTxHash));
        if (! preg_match('/^0x[0-9a-f]{64}$/', $txHash)) {
            throw ValidationException::withMessages(['tx_hash' => ['Provide a valid 66-character VeryChain tx hash (0x...).']]);
        }

        $fresh = EscrowRelease::query()->with('order')->findOrFail($release->id);
        if ($fresh->status === 'confirmed' && strtolower((string) $fresh->tx_hash) === $txHash) {
            return $fresh;
        }

        if ($fresh->status === 'approval_required') {
            throw ValidationException::withMessages(['release' => ['High-value release must pass dual approval before manual settlement.']]);
        }

        if (! in_array($fresh->status, ['awaiting_manual_payout', 'failed', 'pending'], true)) {
            throw ValidationException::withMessages(['release' => ["Release in status {$fresh->status} cannot be manually settled."]]);
        }

        $duplicate = EscrowRelease::query()->where('tx_hash', $txHash)->where('id', '!=', $fresh->id)->exists()
            || EscrowRefund::query()->where('tx_hash', $txHash)->exists()
            || EscrowDeposit::query()->where('tx_hash', $txHash)->exists();

        if ($duplicate) {
            throw ValidationException::withMessages(['tx_hash' => ['Transaction hash is already recorded on another escrow operation.']]);
        }

        // Verify outbound payout strictly on VeryChain JSON-RPC outside DB transaction.
        $chainTx = $this->gateway->getTransactionDetails($txHash);
        $expectedChainId = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613));

        if ($chainTx === null || $chainTx->chainId !== $expectedChainId || $chainTx->receiptSucceeded !== true || $chainTx->confirmations < 1) {
            throw ValidationException::withMessages([
                'tx_hash' => ['Release transaction not found or not yet confirmed succeeded on VeryChain JSON-RPC.'],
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
                'tx_hash' => ['Transaction recipient does not match locked buyer destination address.'],
            ]);
        }

        $net = WeiAmount::fromWei($this->normalizeInt((string) $fresh->net_amount_wei));
        if (bccomp($chainTx->value->toWei(), $net->toWei(), 0) !== 0) {
            throw ValidationException::withMessages([
                'tx_hash' => ["Transaction value ({$chainTx->value->toWei()} wei) does not match net release amount ({$net->toWei()} wei)."],
            ]);
        }

        $gross = WeiAmount::fromWei($this->normalizeInt((string) $fresh->gross_amount_wei));
        $fee = WeiAmount::fromWei($this->normalizeInt((string) $fresh->fee_wei));

        return $this->finalizeConfirmedRelease(
            releaseId: $fresh->id,
            txHash: $txHash,
            gasWei: '0',
            gross: $gross,
            net: $net,
            fee: $fee,
            actorType: StaffUser::class,
            actorId: (int) $operator->id,
            auditAction: 'escrow_release.manual_settled',
            reason: trim($notes),
            request: $request,
        );
    }

    private function shouldUseManualPayout(): bool
    {
        return $this->signer instanceof DisabledDevEscrowSigner
            || PlatformSettingsCatalog::signerMode(true) === 'manual';
    }

    private function finalizeConfirmedRelease(
        int $releaseId,
        string $txHash,
        string $gasWei,
        WeiAmount $gross,
        WeiAmount $net,
        WeiAmount $fee,
        string $actorType,
        int $actorId,
        string $auditAction,
        ?string $reason = null,
        ?Request $request = null,
    ): EscrowRelease {
        return DB::transaction(function () use ($releaseId, $txHash, $gasWei, $gross, $net, $fee, $actorType, $actorId, $auditAction, $reason, $request): EscrowRelease {
            /** @var EscrowRelease $lockedRelease */
            $lockedRelease = EscrowRelease::query()->lockForUpdate()->findOrFail($releaseId);
            if ($lockedRelease->status === 'confirmed') {
                return $lockedRelease;
            }

            /** @var P2POrder $order */
            $order = P2POrder::query()->lockForUpdate()->findOrFail($lockedRelease->order_id);

            $lockedRelease->tx_hash = $txHash;
            $lockedRelease->gas_cost_wei = $gasWei;
            $lockedRelease->status = 'confirmed';
            $lockedRelease->broadcast_at = now();
            $lockedRelease->confirmed_at = now();
            $lockedRelease->save();

            $lines = [
                new LedgerPostingLine('escrow_pending_release_liability', EntryDirection::Debit, AssetCode::VERY, $gross->toWei()),
                new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Credit, AssetCode::VERY, $net->toWei()),
            ];
            if ($fee->isPositive()) {
                $lines[] = new LedgerPostingLine('platform_fee_revenue', EntryDirection::Credit, AssetCode::VERY, $fee->toWei());
            }
            if (bccomp($gasWei, '0', 0) > 0) {
                $lines[] = new LedgerPostingLine('platform_gas_float', EntryDirection::Debit, AssetCode::VERY, $gasWei);
                $lines[] = new LedgerPostingLine('escrow_asset_onchain', EntryDirection::Credit, AssetCode::VERY, $gasWei);
            }

            $journal = $this->ledgerService->postJournal(
                idempotencyKey: "escrow_release_settled:{$lockedRelease->id}",
                description: "Escrow released to {$lockedRelease->destination_address} for order {$order->reference}",
                lines: $lines,
                referenceType: EscrowRelease::class,
                referenceId: (string) $lockedRelease->id,
                postedByType: $actorType,
                postedById: $actorId,
            );

            if ($fee->isPositive()) {
                DB::table('fees')->insert([
                    'order_id' => $order->id,
                    'asset_code' => 'VERY',
                    'fee_wei' => $fee->toWei(),
                    'ledger_journal_id' => $journal->id,
                    'recorded_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->orderService->transition(
                $order,
                OrderStatus::Completed,
                $actorType,
                $actorId,
                'Escrow released on-chain to locked buyer destination.',
                ['release_tx_hash' => $lockedRelease->tx_hash],
            );

            MarketTrade::query()->firstOrCreate(
                ['order_id' => $order->id],
                [
                    'asset_code' => 'VERY',
                    'fiat_currency' => 'NGN',
                    'price_kobo_per_very' => $order->price_kobo_per_very,
                    'volume_wei' => $this->normalizeInt((string) $order->base_very_amount_wei),
                    'fiat_amount_kobo' => $order->fiat_amount_kobo,
                    'is_valid_for_index' => true,
                    'executed_at' => now(),
                ],
            );

            $this->audit->record(
                actorType: $actorType,
                actorId: $actorId,
                action: $auditAction,
                targetType: EscrowRelease::class,
                targetId: $lockedRelease->id,
                reason: $reason,
                afterState: ['tx_hash' => $lockedRelease->tx_hash, 'net_amount_wei' => $net->toWei()],
                request: $request,
            );

            DB::afterCommit(fn () => $this->marketData->invalidateAndRefresh());

            return $lockedRelease;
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
