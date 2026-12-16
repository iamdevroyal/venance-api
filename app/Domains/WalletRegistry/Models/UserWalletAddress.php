<?php

declare(strict_types=1);

namespace App\Domains\WalletRegistry\Models;

use App\Domains\BalanceSync\Models\WalletBalanceSnapshot;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class UserWalletAddress extends Model
{
    protected $table = 'user_wallet_addresses';

    protected $fillable = [
        'user_id',
        'network_id',
        'address',
        'active_address_lock',
        'label',
        'is_primary',
        'is_active',
        'cooling_off_until',
        'last_synced_at',
        'deactivated_at',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'is_active' => 'boolean',
            'cooling_off_until' => 'datetime',
            'last_synced_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function network(): BelongsTo
    {
        return $this->belongsTo(BlockchainNetwork::class, 'network_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(WalletBalanceSnapshot::class, 'wallet_address_id');
    }

    public function latestSnapshot(): HasOne
    {
        return $this->hasOne(WalletBalanceSnapshot::class, 'wallet_address_id')->latestOfMany('synced_at');
    }
}
