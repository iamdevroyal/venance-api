<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\EarnLending\Services\LendingConfigService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function __construct(
        private readonly LendingConfigService $lendingConfig,
    ) {
    }

    public function readiness(): JsonResponse
    {
        $dbOk = false;
        $cacheOk = false;
        $custodyOk = false;

        try {
            DB::select('SELECT 1');
            $dbOk = true;
        } catch (Throwable) {
            $dbOk = false;
        }

        try {
            Cache::put('health:probe', 'ok', 5);
            $cacheOk = Cache::get('health:probe') === 'ok';
        } catch (Throwable) {
            $cacheOk = false;
        }

        try {
            $custodyOk = (bool) ($this->lendingConfig->current()['custody_segregation']['strictly_segregated'] ?? false);
        } catch (Throwable) {
            $custodyOk = false;
        }

        $ready = $dbOk && $cacheOk && $custodyOk;

        return response()->json([
            'status' => $ready ? 'ok' : 'degraded',
            'checks' => [
                'database' => $dbOk,
                'cache' => $cacheOk,
                'segregated_custody' => $custodyOk,
            ],
            'timestamp' => now()->toIso8601String(),
        ], $ready ? 200 : 503);
    }
}
