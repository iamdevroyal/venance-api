<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Models;

use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\P2PMarketplace\Models\P2POrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EscrowRefund extends Model
{
    protected $table = 'escrow_refunds';

    protected $fillable = [
        'order_id',
        'escrow_deposit_id',
        'idempotency_key',
        'destination_address',
        'amount_wei',
        'gas_deducted_wei',
        'tx_hash',
        'status',
        'reason',
        'requires_dual_approval',
        'initiated_by_staff_id',
        'approved_by_staff_id',
        'approved_at',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_wei' => 'string',
            'gas_deducted_wei' => 'string',
            'requires_dual_approval' => 'boolean',
            'approved_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(P2POrder::class, 'order_id');
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(EscrowDeposit::class, 'escrow_deposit_id');
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'initiated_by_staff_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'approved_by_staff_id');
    }
}
