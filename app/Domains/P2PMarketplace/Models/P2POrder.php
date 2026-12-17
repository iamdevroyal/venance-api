<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Models;

use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Models\EscrowRelease;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\PaymentVerification\Models\PaymentRecord;
use App\Domains\PaymentVerification\Models\UserPayoutAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class P2POrder extends Model
{
    protected $table = 'p2p_orders';

    protected $fillable = [
        'reference',
        'advertisement_id',
        'maker_id',
        'taker_id',
        'very_seller_id',
        'very_buyer_id',
        'seller_linked_address',
        'buyer_destination_address',
        'payout_account_id',
        'escrow_address',
        'price_kobo_per_very',
        'base_very_amount_wei',
        'unique_suffix_wei',
        'expected_deposit_wei',
        'open_expected_deposit_lock',
        'fiat_amount_kobo',
        'fee_wei',
        'status',
        'deposit_deadline_at',
        'payment_deadline_at',
        'escrow_funded_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'price_kobo_per_very' => 'integer',
            'base_very_amount_wei' => 'string',
            'unique_suffix_wei' => 'string',
            'expected_deposit_wei' => 'string',
            'fiat_amount_kobo' => 'integer',
            'fee_wei' => 'string',
            'deposit_deadline_at' => 'datetime',
            'payment_deadline_at' => 'datetime',
            'escrow_funded_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function advertisement(): BelongsTo
    {
        return $this->belongsTo(P2PAdvertisement::class, 'advertisement_id');
    }

    public function verySeller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'very_seller_id');
    }

    public function veryBuyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'very_buyer_id');
    }

    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(UserPayoutAccount::class, 'payout_account_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(P2POrderEvent::class, 'order_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(P2POrderMessage::class, 'order_id');
    }

    public function paymentRecords(): HasMany
    {
        return $this->hasMany(PaymentRecord::class, 'order_id');
    }

    public function escrowDeposit(): HasOne
    {
        return $this->hasOne(EscrowDeposit::class, 'order_id');
    }

    public function escrowRelease(): HasOne
    {
        return $this->hasOne(EscrowRelease::class, 'order_id');
    }

    public function resolveRouteBinding(mixed $value, $field = null): ?self
    {
        $clean = trim((string) $value);
        if ($clean === '') {
            return null;
        }

        if (ctype_digit($clean)) {
            return static::query()->where('id', (int) $clean)->first();
        }

        if (! preg_match('/^VN-[A-Z0-9_-]{4,32}$/i', $clean)) {
            return null;
        }

        return static::query()
            ->whereRaw('UPPER(reference) = ?', [strtoupper($clean)])
            ->first();
    }
}
