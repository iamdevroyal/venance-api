<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Models;

use App\Domains\Ledger\Models\LedgerJournal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LendingPosition extends Model
{
    protected $table = 'lending_positions';

    protected $fillable = [
        'reference',
        'user_id',
        'pool_id',
        'sender_linked_address',
        'base_very_amount_wei',
        'unique_suffix_wei',
        'expected_deposit_wei',
        'open_expected_deposit_lock',
        'deposit_tx_hash',
        'withdrawal_tx_hash',
        'principal_wei',
        'accrued_yield_wei',
        'withdrawn_wei',
        'status',
        'terms_version',
        'consent_accepted_at',
        'unlocks_at',
        'deposit_deadline_at',
        'funded_at',
        'withdrawal_requested_at',
        'withdrawn_at',
        'deposit_journal_id',
        'withdrawal_journal_id',
    ];

    protected function casts(): array
    {
        return [
            'base_very_amount_wei' => 'string',
            'unique_suffix_wei' => 'string',
            'expected_deposit_wei' => 'string',
            'principal_wei' => 'string',
            'accrued_yield_wei' => 'string',
            'withdrawn_wei' => 'string',
            'consent_accepted_at' => 'datetime',
            'unlocks_at' => 'datetime',
            'deposit_deadline_at' => 'datetime',
            'funded_at' => 'datetime',
            'withdrawal_requested_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pool(): BelongsTo
    {
        return $this->belongsTo(LendingPool::class, 'pool_id');
    }

    public function depositJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'deposit_journal_id');
    }

    public function withdrawalJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'withdrawal_journal_id');
    }
}
