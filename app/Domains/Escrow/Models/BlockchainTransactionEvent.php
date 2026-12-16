<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Models;

use Illuminate\Database\Eloquent\Model;

class BlockchainTransactionEvent extends Model
{
    protected $table = 'blockchain_transaction_events';

    protected $fillable = [
        'blockchain_transaction_id',
        'event_type',
        'block_number',
        'block_hash',
        'details',
        'observed_at',
    ];

    protected function casts(): array
    {
        return [
            'block_number' => 'integer',
            'details' => 'array',
            'observed_at' => 'datetime',
        ];
    }
}
