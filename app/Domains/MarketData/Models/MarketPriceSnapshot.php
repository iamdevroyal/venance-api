<?php

declare(strict_types=1);

namespace App\Domains\MarketData\Models;

use Illuminate\Database\Eloquent\Model;

class MarketPriceSnapshot extends Model
{
    protected $table = 'market_price_snapshots';

    protected $fillable = [
        'asset_code',
        'fiat_currency',
        'window_label',
        'latest_price_kobo',
        'median_price_kobo',
        'vwap_price_kobo',
        'best_buy_kobo',
        'best_sell_kobo',
        'spread_kobo',
        'trade_count',
        'total_volume_wei',
        'confidence_level',
        'calculated_at',
    ];

    protected function casts(): array
    {
        return [
            'latest_price_kobo' => 'integer',
            'median_price_kobo' => 'integer',
            'vwap_price_kobo' => 'integer',
            'best_buy_kobo' => 'integer',
            'best_sell_kobo' => 'integer',
            'spread_kobo' => 'integer',
            'trade_count' => 'integer',
            'total_volume_wei' => 'string',
            'calculated_at' => 'datetime',
        ];
    }
}
