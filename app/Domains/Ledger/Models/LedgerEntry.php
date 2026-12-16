<?php

declare(strict_types=1);

namespace App\Domains\Ledger\Models;

use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Exceptions\LedgerInvariantException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ledger_entries';

    protected $fillable = [
        'journal_id',
        'account_id',
        'direction',
        'asset_code',
        'amount_base_units',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'direction' => EntryDirection::class,
            'asset_code' => AssetCode::class,
            'amount_base_units' => 'string',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LedgerInvariantException('Ledger entries are immutable and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new LedgerInvariantException('Ledger entries are immutable and cannot be deleted.');
        });
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'journal_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
