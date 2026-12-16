<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Models;

use Illuminate\Database\Eloquent\Model;

class EscrowWalletConfiguration extends Model
{
    protected $table = 'escrow_wallet_configuration';

    protected $fillable = [
        'network_id',
        'address',
        'label',
        'max_liability_wei',
        'current_open_liability_wei',
        'high_value_threshold_wei',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'max_liability_wei' => 'string',
            'current_open_liability_wei' => 'string',
            'high_value_threshold_wei' => 'string',
            'is_active' => 'boolean',
        ];
    }
}
