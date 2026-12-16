<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Models;

use App\Domains\Ledger\Models\LedgerJournal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoanRepayment extends Model
{
    protected $table = 'loan_repayments';

    protected $fillable = [
        'reference',
        'loan_id',
        'user_id',
        'idempotency_key',
        'amount_ngn_kobo',
        'principal_component_kobo',
        'interest_component_kobo',
        'payment_reference',
        'ledger_journal_id',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_ngn_kobo' => 'integer',
            'principal_component_kobo' => 'integer',
            'interest_component_kobo' => 'integer',
            'paid_at' => 'datetime',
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

    public function ledgerJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'ledger_journal_id');
    }
}
