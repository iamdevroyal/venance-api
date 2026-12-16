<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Models;

use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\PaymentVerification\Models\PaymentMethod;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class P2PAdvertisement extends Model
{
    protected $table = 'p2p_advertisements';

    protected $fillable = [
        'user_id',
        'side',
        'asset_code',
        'fiat_currency',
        'price_kobo_per_very',
        'total_quantity_wei',
        'available_quantity_wei',
        'min_order_wei',
        'max_order_wei',
        'payment_method_id',
        'payout_account_id',
        'terms',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'side' => AdSide::class,
            'price_kobo_per_very' => 'integer',
            'total_quantity_wei' => 'string',
            'available_quantity_wei' => 'string',
            'min_order_wei' => 'string',
            'max_order_wei' => 'string',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(UserPayoutAccount::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(P2POrder::class, 'advertisement_id');
    }
}
