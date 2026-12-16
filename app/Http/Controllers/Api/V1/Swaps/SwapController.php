<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Swaps;

use App\Domains\Swaps\Models\LiquiditySource;
use App\Domains\Swaps\Models\SwapExecution;
use App\Domains\Swaps\Models\SwapQuote;
use App\Domains\Swaps\Services\SwapConfigService;
use App\Domains\Swaps\Services\SwapService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SwapController extends Controller
{
    public function __construct(
        private readonly SwapService $swaps,
        private readonly SwapConfigService $config,
    ) {
    }

    public function info(): JsonResponse
    {
        $sources = LiquiditySource::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['asset_code', 'name', 'indicative_rate_kobo_per_very', 'is_active']);

        $indicativeRate = $sources->firstWhere('indicative_rate_kobo_per_very', '>', 0)?->indicative_rate_kobo_per_very;

        return response()->json([
            'config' => $this->config->current(),
            'indicative_rate_kobo_per_very' => $indicativeRate !== null ? (int) $indicativeRate : null,
            'sources' => $sources,
        ]);
    }

    public function requestQuote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_asset' => ['required', 'string', 'max:16'],
            'to_asset' => ['required', 'string', 'max:16'],
            'input_amount_base_units' => ['required', 'string', 'regex:/^\d+$/'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        $quote = $this->swaps->requestQuote(
            user: $user,
            fromAsset: $validated['from_asset'],
            toAsset: $validated['to_asset'],
            inputAmountBaseUnits: $validated['input_amount_base_units'],
        );

        return response()->json(['quote' => $quote], 201);
    }

    public function executeQuote(Request $request, SwapQuote $quote): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['sometimes', 'string', 'min:4', 'max:128'],
            'destination_address' => ['sometimes', 'nullable', 'string', 'size:42'],
            'payout_account_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $key = (string) ($request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? ''));

        $execution = $this->swaps->executeQuote(
            user: $user,
            quote: $quote,
            idempotencyKey: $key,
            destinationAddress: $validated['destination_address'] ?? null,
            payoutAccountId: isset($validated['payout_account_id']) ? (int) $validated['payout_account_id'] : null,
        );

        return response()->json(['execution' => $execution]);
    }

    public function executions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $items = SwapExecution::query()
            ->where('user_id', $user->id)
            ->with('quote')
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json($items);
    }
}
