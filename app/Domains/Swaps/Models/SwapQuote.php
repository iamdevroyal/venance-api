<?php

declare(strict_types=1);

namespace App\Domains\Swaps\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SwapQuote extends Model
{
    protected $table = 'swap_quotes';

    protected $fillable = [
        'reference',
        'user_id',
        'liquidity_source_id',
        'from_asset',
        'to_asset',
        'rate_kobo_per_very',
        'input_amount_base_units',
        'gross_output_base_units',
        'fee_base_units',
        'net_output_base_units',
        'fee_asset',
        'reserved_amount_base_units',
        'reserved_asset',
        'status',
        'expires_at',
        'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'rate_kobo_per_very' => 'integer',
            'input_amount_base_units' => 'string',
            'gross_output_base_units' => 'string',
            'fee_base_units' => 'string',
            'net_output_base_units' => 'string',
            'reserved_amount_base_units' => 'string',
            'expires_at' => 'datetime',
            'executed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function liquiditySource(): BelongsTo
    {
        return $this->belongsTo(LiquiditySource::class, 'liquidity_source_id');
    }

    public function execution(): HasOne
    {
        return $this->hasOne(SwapExecution::class, 'quote_id');
    }
}
