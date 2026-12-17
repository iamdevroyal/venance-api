<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Models;

use App\Domains\Ledger\Models\LedgerJournal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollateralPosition extends Model
{
    protected $table = 'collateral_positions';

    protected $fillable = [
        'reference',
        'loan_id',
        'user_id',
        'vault_address',
        'sender_linked_address',
        'base_very_amount_wei',
        'unique_suffix_wei',
        'expected_deposit_wei',
        'open_expected_deposit_lock',
        'deposit_tx_hash',
        'release_tx_hash',
        'locked_very_wei',
        'released_very_wei',
        'liquidated_very_wei',
        'status',
        'deposit_deadline_at',
        'locked_at',
        'released_at',
        'collateral_journal_id',
    ];

    protected function casts(): array
    {
        return [
            'base_very_amount_wei' => 'string',
            'unique_suffix_wei' => 'string',
            'expected_deposit_wei' => 'string',
            'locked_very_wei' => 'string',
            'released_very_wei' => 'string',
            'liquidated_very_wei' => 'string',
            'deposit_deadline_at' => 'datetime',
            'locked_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function collateralJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'collateral_journal_id');
    }
}
