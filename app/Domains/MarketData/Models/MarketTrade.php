<?php

declare(strict_types=1);

namespace App\Domains\MarketData\Models;

use Illuminate\Database\Eloquent\Model;

class MarketTrade extends Model
{
    protected $table = 'market_trades';

    protected $fillable = [
        'order_id',
        'asset_code',
        'fiat_currency',
        'price_kobo_per_very',
        'volume_wei',
        'fiat_amount_kobo',
        'is_valid_for_index',
        'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'price_kobo_per_very' => 'integer',
            'volume_wei' => 'string',
            'fiat_amount_kobo' => 'integer',
            'is_valid_for_index' => 'boolean',
            'executed_at' => 'datetime',
        ];
    }
}
