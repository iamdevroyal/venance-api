<?php

declare(strict_types=1);

namespace App\Domains\WalletRegistry\Models;

use Illuminate\Database\Eloquent\Model;

class BlockchainNetwork extends Model
{
    protected $table = 'blockchain_networks';

    protected $fillable = [
        'code',
        'name',
        'chain_id',
        'native_symbol',
        'native_decimals',
        'rpc_url',
        'explorer_url',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'chain_id' => 'integer',
            'native_decimals' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
