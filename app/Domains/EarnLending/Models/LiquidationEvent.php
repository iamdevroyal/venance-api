<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Models;

use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\Ledger\Models\LedgerJournal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiquidationEvent extends Model
{
    protected $table = 'liquidation_events';

    protected $fillable = [
        'reference',
        'loan_id',
        'collateral_position_id',
        'triggered_by_staff_id',
        'approved_by_staff_id',
        'status',
        'liquidation_type',
        'ltv_bps_at_trigger',
        'valuation_rate_kobo_per_very',
        'collateral_liquidated_wei',
        'gross_ngn_proceeds_kobo',
        'debt_settled_kobo',
        'penalty_kobo',
        'surplus_very_wei',
        'reason',
        'ledger_journal_id',
        'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'ltv_bps_at_trigger' => 'integer',
            'valuation_rate_kobo_per_very' => 'integer',
            'collateral_liquidated_wei' => 'string',
            'gross_ngn_proceeds_kobo' => 'integer',
            'debt_settled_kobo' => 'integer',
            'penalty_kobo' => 'integer',
            'surplus_very_wei' => 'string',
            'executed_at' => 'datetime',
        ];
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }

    public function collateralPosition(): BelongsTo
    {
        return $this->belongsTo(CollateralPosition::class, 'collateral_position_id');
    }

    public function approvedByStaff(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'approved_by_staff_id');
    }

    public function ledgerJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'ledger_journal_id');
    }
}
