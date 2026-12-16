<?php

declare(strict_types=1);

namespace App\Domains\Ledger\Models;

use App\Domains\Ledger\Enums\JournalType;
use App\Domains\Ledger\Exceptions\LedgerInvariantException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LedgerJournal extends Model
{
    protected $table = 'ledger_journals';

    protected $fillable = [
        'idempotency_key',
        'journal_type',
        'reverses_journal_id',
        'reference_type',
        'reference_id',
        'description',
        'posted_by_type',
        'posted_by_id',
        'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'journal_type' => JournalType::class,
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LedgerInvariantException('Ledger journals are immutable; post a reversing journal instead.');
        });

        static::deleting(function (): never {
            throw new LedgerInvariantException('Ledger journals cannot be deleted.');
        });
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'journal_id');
    }

    public function reversedJournal(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_journal_id');
    }
}
