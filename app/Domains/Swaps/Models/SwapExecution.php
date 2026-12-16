<?php

declare(strict_types=1);

namespace App\Domains\Swaps\Models;

use App\Domains\Ledger\Models\LedgerJournal;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SwapExecution extends Model
{
    protected $table = 'swap_executions';

    protected $fillable = [
        'reference',
        'quote_id',
        'user_id',
        'liquidity_source_id',
        'idempotency_key',
        'destination_address',
        'payout_account_id',
        'status',
        'settlement_reference',
        'ledger_journal_id',
        'failure_reason',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
        ];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(SwapQuote::class, 'quote_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function liquiditySource(): BelongsTo
    {
        return $this->belongsTo(LiquiditySource::class, 'liquidity_source_id');
    }

    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(UserPayoutAccount::class, 'payout_account_id');
    }

    public function ledgerJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'ledger_journal_id');
    }
}
