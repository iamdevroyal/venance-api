<?php

declare(strict_types=1);

namespace App\Domains\Store\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderTransaction extends Model
{
    protected $table = 'provider_transactions';

    protected $fillable = [
        'order_id',
        'provider_code',
        'operation',
        'request_reference',
        'provider_transaction_id',
        'idempotency_key',
        'status',
        'amount_kobo',
        'request_payload',
        'response_payload',
        'http_status',
        'error_message',
        'attempt_number',
        'responded_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_kobo' => 'integer',
            'request_payload' => 'array',
            'response_payload' => 'array',
            'http_status' => 'integer',
            'attempt_number' => 'integer',
            'responded_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(StoreOrder::class, 'order_id');
    }
}
