<?php

declare(strict_types=1);

namespace App\Domains\AdminAudit\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class AdminAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'admin_audit_logs';

    protected $fillable = [
        'actor_type',
        'actor_id',
        'action',
        'target_type',
        'target_id',
        'reason',
        'before_state',
        'after_state',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'before_state' => 'array',
            'after_state' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Audit logs are immutable.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Audit logs cannot be deleted.');
        });
    }
}
