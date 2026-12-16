<?php

declare(strict_types=1);

namespace App\Domains\EarnLending\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LendingPool extends Model
{
    protected $table = 'lending_pools';

    protected $fillable = [
        'code',
        'name',
        'asset_code',
        'pool_wallet_address',
        'product_terms_version',
        'risk_disclosure_summary',
        'yield_model',
        'base_apr_bps',
        'utilization_multiplier_bps',
        'platform_fee_bps',
        'capacity_wei',
        'total_supplied_wei',
        'total_borrowed_wei',
        'accrued_yield_wei',
        'min_deposit_wei',
        'max_user_concentration_bps',
        'lockup_days',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'base_apr_bps' => 'integer',
            'utilization_multiplier_bps' => 'integer',
            'platform_fee_bps' => 'integer',
            'capacity_wei' => 'string',
            'total_supplied_wei' => 'string',
            'total_borrowed_wei' => 'string',
            'accrued_yield_wei' => 'string',
            'min_deposit_wei' => 'string',
            'max_user_concentration_bps' => 'integer',
            'lockup_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function positions(): HasMany
    {
        return $this->hasMany(LendingPosition::class, 'pool_id');
    }
}
