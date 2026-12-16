<?php

declare(strict_types=1);

namespace App\Domains\Swaps\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LiquiditySource extends Model
{
    protected $table = 'liquidity_sources';

    protected $fillable = [
        'code',
        'name',
        'source_type',
        'asset_code',
        'available_balance_base_units',
        'reserved_balance_base_units',
        'indicative_rate_kobo_per_very',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'available_balance_base_units' => 'string',
            'reserved_balance_base_units' => 'string',
            'indicative_rate_kobo_per_very' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(SwapQuote::class, 'liquidity_source_id');
    }

    public function executions(): HasMany
    {
        return $this->hasMany(SwapExecution::class, 'liquidity_source_id');
    }
}
