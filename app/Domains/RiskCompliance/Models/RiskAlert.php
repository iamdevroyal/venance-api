<?php

declare(strict_types=1);

namespace App\Domains\RiskCompliance\Models;

use Illuminate\Database\Eloquent\Model;

class RiskAlert extends Model
{
    protected $table = 'risk_alerts';

    protected $fillable = [
        'user_id',
        'order_id',
        'escrow_deposit_id',
        'alert_type',
        'severity',
        'status',
        'details',
        'resolved_by_staff_id',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'resolved_at' => 'datetime',
        ];
    }
}
