<?php

declare(strict_types=1);

namespace App\Domains\AdminAudit\Services;

use App\Domains\AdminAudit\Models\AdminAuditLog;
use Illuminate\Http\Request;

class AdminAuditService
{
    /**
     * @param  array<string, mixed>|null  $beforeState
     * @param  array<string, mixed>|null  $afterState
     */
    public function record(
        string $actorType,
        ?int $actorId,
        string $action,
        ?string $targetType = null,
        string|int|null $targetId = null,
        ?string $reason = null,
        ?array $beforeState = null,
        ?array $afterState = null,
        ?Request $request = null,
    ): AdminAuditLog {
        return AdminAuditLog::query()->create([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId !== null ? (string) $targetId : null,
            'reason' => $reason,
            'before_state' => $beforeState,
            'after_state' => $afterState,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'created_at' => now(),
        ]);
    }
}
