<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Models;

use Illuminate\Database\Eloquent\Model;

class P2POrderMessage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'p2p_order_messages';

    protected $fillable = [
        'order_id',
        'sender_type',
        'sender_id',
        'body',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
