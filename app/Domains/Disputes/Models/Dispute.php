<?php

declare(strict_types=1);

namespace App\Domains\Disputes\Models;

use App\Domains\P2PMarketplace\Models\P2POrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Dispute extends Model
{
    protected $table = 'disputes';

    protected $fillable = [
        'order_id',
        'opened_by_user_id',
        'assigned_staff_id',
        'reason_code',
        'description',
        'status',
        'resolution_note',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(P2POrder::class, 'order_id');
    }
}
