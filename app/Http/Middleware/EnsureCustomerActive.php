<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\IdentityAccess\Enums\AccountStatus;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('customer');

        if (! $user instanceof User) {
            return response()->json(['message' => 'Customer authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        if ($user->status !== AccountStatus::Active) {
            return response()->json([
                'message' => 'Account status does not permit this action.',
                'account_status' => $user->status->value,
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
