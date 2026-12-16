<?php

declare(strict_types=1);

namespace App\Domains\BalanceSync\Models;

use App\Domains\WalletRegistry\Models\UserWalletAddress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletBalanceSnapshot extends Model
{
    protected $table = 'wallet_balance_snapshots';

    protected $fillable = [
        'wallet_address_id',
        'balance_wei',
        'block_number',
        'rpc_provider',
        'is_stale',
        'error_message',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'balance_wei' => 'string',
            'block_number' => 'integer',
            'is_stale' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    public function walletAddress(): BelongsTo
    {
        return $this->belongsTo(UserWalletAddress::class, 'wallet_address_id');
    }
}
