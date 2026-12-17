<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Models;

use App\Domains\Ledger\Models\LedgerJournal;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Loan extends Model
{
    protected $table = 'loans';

    protected $fillable = [
        'reference',
        'user_id',
        'payout_account_id',
        'loan_currency',
        'principal_ngn_kobo',
        'fee_ngn_kobo',
        'interest_accrued_ngn_kobo',
        'repaid_ngn_kobo',
        'interest_apr_bps',
        'term_days',
        'initial_ltv_bps',
        'margin_call_ltv_bps',
        'liquidation_ltv_bps',
        'current_ltv_bps',
        'valuation_rate_kobo_per_very',
        'last_valuated_at',
        'status',
        'disbursement_status',
        'disbursement_reference',
        'terms_version',
        'consent_accepted_at',
        'disbursed_at',
        'due_at',
        'cure_deadline_at',
        'repaid_at',
        'disbursement_journal_id',
    ];

    protected function casts(): array
    {
        return [
            'principal_ngn_kobo' => 'integer',
            'fee_ngn_kobo' => 'integer',
            'interest_accrued_ngn_kobo' => 'integer',
            'repaid_ngn_kobo' => 'integer',
            'interest_apr_bps' => 'integer',
            'term_days' => 'integer',
            'initial_ltv_bps' => 'integer',
            'margin_call_ltv_bps' => 'integer',
            'liquidation_ltv_bps' => 'integer',
            'current_ltv_bps' => 'integer',
            'valuation_rate_kobo_per_very' => 'integer',
            'last_valuated_at' => 'datetime',
            'consent_accepted_at' => 'datetime',
            'disbursed_at' => 'datetime',
            'due_at' => 'datetime',
            'cure_deadline_at' => 'datetime',
            'repaid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(UserPayoutAccount::class, 'payout_account_id');
    }

    public function collateralPosition(): HasOne
    {
        return $this->hasOne(CollateralPosition::class, 'loan_id');
    }

    public function repayments(): HasMany
    {
        return $this->hasMany(LoanRepayment::class, 'loan_id');
    }

    public function liquidationEvents(): HasMany
    {
        return $this->hasMany(LiquidationEvent::class, 'loan_id');
    }

    public function disbursementJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'disbursement_journal_id');
    }
}
