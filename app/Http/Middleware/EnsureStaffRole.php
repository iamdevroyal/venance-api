<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\IdentityAccess\Models\StaffUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStaffRole
{
    public function handle(Request $request, Closure $next, string ...$allowedRoles): Response
    {
        $staff = $request->user('staff');

        if (! $staff instanceof StaffUser) {
            return response()->json(['message' => 'Staff authentication required.'], Response::HTTP_FORBIDDEN);
        }

        if (! $staff->is_active) {
            return response()->json(['message' => 'Staff account is disabled.'], Response::HTTP_FORBIDDEN);
        }

        if ($allowedRoles !== [] && ! in_array($staff->role->value, $allowedRoles, true)) {
            return response()->json(['message' => 'Insufficient staff role permissions.'], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
