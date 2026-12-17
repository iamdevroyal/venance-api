<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Models;

use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\P2PMarketplace\Models\P2POrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EscrowRelease extends Model
{
    protected $table = 'escrow_releases';

    protected $fillable = [
        'order_id',
        'idempotency_key',
        'destination_address',
        'gross_amount_wei',
        'fee_wei',
        'net_amount_wei',
        'gas_cost_wei',
        'tx_hash',
        'status',
        'requires_dual_approval',
        'initiated_by_type',
        'initiated_by_id',
        'approved_by_staff_id',
        'approved_at',
        'broadcast_at',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'gross_amount_wei' => 'string',
            'fee_wei' => 'string',
            'net_amount_wei' => 'string',
            'gas_cost_wei' => 'string',
            'requires_dual_approval' => 'boolean',
            'approved_at' => 'datetime',
            'broadcast_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(P2POrder::class, 'order_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'approved_by_staff_id');
    }
}
