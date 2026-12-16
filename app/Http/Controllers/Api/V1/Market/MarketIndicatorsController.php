<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Market;

use App\Domains\MarketData\Services\MarketDataService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MarketIndicatorsController extends Controller
{
    public function __construct(
        private readonly MarketDataService $marketData,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        $window = $request->query('window') === '7d' ? '7d' : '24h';

        return response()->json($this->marketData->getCachedIndicators($window));
    }

    public function history(Request $request): JsonResponse
    {
        $window = $request->query('window') === '7d' ? '7d' : '24h';
        $limit = (int) $request->query('limit', 48);

        return response()->json([
            'window' => $window,
            'snapshots' => $this->marketData->getHistoricalSnapshots($window, $limit),
        ]);
    }
}
