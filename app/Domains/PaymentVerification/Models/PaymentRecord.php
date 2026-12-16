<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Models;

use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRecord extends Model
{
    protected $table = 'payment_records';

    protected $fillable = [
        'order_id',
        'payer_user_id',
        'payout_account_id',
        'amount_kobo',
        'currency_code',
        'payment_reference',
        'evidence_path',
        'verification_source',
        'status',
        'verified_by_type',
        'verified_by_id',
        'verified_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount_kobo' => 'integer',
            'verified_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(P2POrder::class, 'order_id');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id');
    }

    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(UserPayoutAccount::class, 'payout_account_id');
    }
}
