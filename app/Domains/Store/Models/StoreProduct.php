<?php

declare(strict_types=1);

namespace App\Domains\Store\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreProduct extends Model
{
    protected $table = 'store_products';

    protected $fillable = [
        'code',
        'provider_code',
        'provider_product_code',
        'category',
        'name',
        'description',
        'country_code',
        'currency_code',
        'denomination_type',
        'min_amount_kobo',
        'max_amount_kobo',
        'fixed_amount_kobo',
        'delivery_expectation',
        'accepts_very',
        'accepts_ngn',
        'is_active',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'min_amount_kobo' => 'integer',
            'max_amount_kobo' => 'integer',
            'fixed_amount_kobo' => 'integer',
            'accepts_very' => 'boolean',
            'accepts_ngn' => 'boolean',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(StoreOrder::class, 'product_id');
    }
}
