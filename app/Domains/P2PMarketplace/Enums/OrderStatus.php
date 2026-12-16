<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Enums;

enum OrderStatus: string
{
    case Created = 'created';
    case AwaitingVeryDeposit = 'awaiting_very_deposit';
    case DepositSubmitted = 'deposit_submitted';
    case AwaitingChainConfirmation = 'awaiting_chain_confirmation';
    case EscrowFunded = 'escrow_funded';
    case AwaitingSettlementPayment = 'awaiting_settlement_payment';
    case PaymentMarkedSent = 'payment_marked_sent';
    case PaymentUnderVerification = 'payment_under_verification';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Disputed = 'disputed';
    case RefundPending = 'refund_pending';
    case Refunded = 'refunded';
    case Escalated = 'escalated';

    /**
     * @return array<int, self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Created => [self::AwaitingVeryDeposit, self::Cancelled],
            self::AwaitingVeryDeposit => [
                self::DepositSubmitted,
                self::AwaitingChainConfirmation,
                self::Cancelled,
                self::Expired,
            ],
            self::DepositSubmitted => [
                self::AwaitingChainConfirmation,
                self::Disputed,
                self::RefundPending,
            ],
            self::AwaitingChainConfirmation => [
                self::EscrowFunded,
                self::Disputed,
                self::RefundPending,
            ],
            self::EscrowFunded => [
                self::AwaitingSettlementPayment,
                self::Disputed,
                self::RefundPending,
            ],
            self::AwaitingSettlementPayment => [
                self::PaymentMarkedSent,
                self::Disputed,
                self::Expired,
            ],
            self::PaymentMarkedSent => [
                self::PaymentUnderVerification,
                self::Disputed,
            ],
            self::PaymentUnderVerification => [
                self::Completed,
                self::Disputed,
                self::RefundPending,
            ],
            self::Disputed => [
                self::Escalated,
                self::RefundPending,
                self::Completed,
            ],
            self::Escalated => [
                self::RefundPending,
                self::Completed,
            ],
            self::Expired => [
                self::RefundPending,
                self::Disputed,
            ],
            self::RefundPending => [self::Refunded],
            self::Completed, self::Cancelled, self::Refunded => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    public function isOpenEscrowLiability(): bool
    {
        return in_array($this, [
            self::Created,
            self::AwaitingVeryDeposit,
            self::DepositSubmitted,
            self::AwaitingChainConfirmation,
            self::EscrowFunded,
            self::AwaitingSettlementPayment,
            self::PaymentMarkedSent,
            self::PaymentUnderVerification,
            self::Disputed,
            self::Escalated,
            self::RefundPending,
        ], true);
    }
}
