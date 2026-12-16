<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class P2POrderEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'p2p_order_events';

    protected $fillable = [
        'order_id',
        'from_status',
        'to_status',
        'actor_type',
        'actor_id',
        'note',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(P2POrder::class, 'order_id');
    }
}
