<?php

declare(strict_types=1);

namespace App\Domains\PaymentVerification\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserPayoutAccount extends Model
{
    protected $table = 'user_payout_accounts';

    protected $fillable = [
        'user_id',
        'payment_method_id',
        'bank_code',
        'bank_name',
        'account_number',
        'account_name',
        'kyc_name_match_score',
        'kyc_name_matched',
        'is_verified',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'kyc_name_match_score' => 'integer',
            'kyc_name_matched' => 'boolean',
            'is_verified' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }
}
