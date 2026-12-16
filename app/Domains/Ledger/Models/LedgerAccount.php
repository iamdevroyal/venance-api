<?php

declare(strict_types=1);

namespace App\Domains\Ledger\Models;

use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LedgerAccount extends Model
{
    protected $table = 'ledger_accounts';

    protected $fillable = [
        'code',
        'name',
        'asset_code',
        'normal_balance',
        'balance_base_units',
        'is_system',
    ];

    protected function casts(): array
    {
        return [
            'asset_code' => AssetCode::class,
            'normal_balance' => EntryDirection::class,
            'balance_base_units' => 'string',
            'is_system' => 'boolean',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'account_id');
    }
}
