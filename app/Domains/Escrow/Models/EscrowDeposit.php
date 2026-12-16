<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Models;

use App\Domains\P2PMarketplace\Models\P2POrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EscrowDeposit extends Model
{
    protected $table = 'escrow_deposits';

    protected $fillable = [
        'order_id',
        'tx_hash',
        'blockchain_transaction_id',
        'from_address',
        'to_address',
        'amount_wei',
        'status',
        'exception_reason',
        'submitted_by_user_id',
        'reviewed_by_staff_id',
        'resolution_notes',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_wei' => 'string',
            'confirmed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(P2POrder::class, 'order_id');
    }

    public function blockchainTransaction(): BelongsTo
    {
        return $this->belongsTo(BlockchainTransaction::class, 'blockchain_transaction_id');
    }
}
