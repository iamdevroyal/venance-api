<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BlockchainTransaction extends Model
{
    protected $table = 'blockchain_transactions';

    protected $fillable = [
        'network_id',
        'tx_hash',
        'from_address',
        'to_address',
        'value_wei',
        'block_number',
        'block_hash',
        'receipt_status',
        'confirmations',
        'raw_payload',
        'rpc_provider',
        'first_seen_at',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'value_wei' => 'string',
            'block_number' => 'integer',
            'receipt_status' => 'boolean',
            'confirmations' => 'integer',
            'raw_payload' => 'array',
            'first_seen_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(BlockchainTransactionEvent::class, 'blockchain_transaction_id');
    }
}
