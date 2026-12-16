<?php

declare(strict_types=1);

namespace App\Domains\Store\Models;

use App\Domains\Ledger\Models\LedgerJournal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreOrder extends Model
{
    protected $table = 'store_orders';

    protected $fillable = [
        'reference',
        'user_id',
        'product_id',
        'category',
        'provider_code',
        'idempotency_key',
        'payment_method',
        'recipient_identifier',
        'quantity',
        'denomination_kobo',
        'subtotal_kobo',
        'fee_kobo',
        'total_ngn_kobo',
        'rate_kobo_per_very',
        'base_very_amount_wei',
        'unique_suffix_wei',
        'expected_very_deposit_wei',
        'open_expected_deposit_lock',
        'escrow_address',
        'sender_linked_address',
        'deposit_tx_hash',
        'payment_reference',
        'provider_reference',
        'status',
        'payment_journal_id',
        'fulfilment_journal_id',
        'refund_journal_id',
        'failure_reason',
        'receipt_payload',
        'payment_deadline_at',
        'paid_at',
        'fulfilled_at',
        'failed_at',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'denomination_kobo' => 'integer',
            'subtotal_kobo' => 'integer',
            'fee_kobo' => 'integer',
            'total_ngn_kobo' => 'integer',
            'rate_kobo_per_very' => 'integer',
            'base_very_amount_wei' => 'string',
            'unique_suffix_wei' => 'string',
            'expected_very_deposit_wei' => 'string',
            'receipt_payload' => 'array',
            'payment_deadline_at' => 'datetime',
            'paid_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'failed_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(StoreProduct::class, 'product_id');
    }

    public function providerTransactions(): HasMany
    {
        return $this->hasMany(ProviderTransaction::class, 'order_id');
    }

    public function paymentJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'payment_journal_id');
    }

    public function fulfilmentJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'fulfilment_journal_id');
    }

    public function refundJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'refund_journal_id');
    }
}
