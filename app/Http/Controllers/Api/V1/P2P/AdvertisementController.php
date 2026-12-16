<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\P2P;

use App\Domains\P2PMarketplace\Enums\AdSide;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Services\P2PAdvertisementService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class AdvertisementController extends Controller
{
    public function __construct(
        private readonly P2PAdvertisementService $service,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = P2PAdvertisement::query()
            ->where('status', 'active')
            ->with('owner:id,kyc_tier');

        if ($request->filled('side') && in_array($request->query('side'), ['buy', 'sell'], true)) {
            $query->where('side', $request->query('side'));
        }

        return response()->json($query->orderBy('price_kobo_per_very')->paginate(25));
    }

    public function mine(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $ads = P2PAdvertisement::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->get();

        return response()->json(['advertisements' => $ads]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'side' => ['required', Rule::in(['buy', 'sell'])],
            'price_kobo_per_very' => ['required', 'integer', 'min:1'],
            'total_quantity_wei' => ['required', 'regex:/^[1-9]\d*$/'],
            'min_order_wei' => ['required', 'regex:/^[1-9]\d*$/'],
            'max_order_wei' => ['required', 'regex:/^[1-9]\d*$/'],
            'payout_account_id' => ['nullable', 'integer'],
            'terms' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        $ad = $this->service->create(
            maker: $user,
            side: AdSide::from($validated['side']),
            priceKoboPerVery: (int) $validated['price_kobo_per_very'],
            totalQuantityWei: $validated['total_quantity_wei'],
            minOrderWei: $validated['min_order_wei'],
            maxOrderWei: $validated['max_order_wei'],
            payoutAccountId: $validated['payout_account_id'] ?? null,
            terms: $validated['terms'] ?? null,
        );

        return response()->json(['advertisement' => $ad], Response::HTTP_CREATED);
    }

    public function updateStatus(Request $request, P2PAdvertisement $ad): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        if ((int) $ad->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Advertisement not found.'], Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'paused', 'closed'])],
        ]);

        $ad->status = $validated['status'];
        $ad->save();

        return response()->json(['advertisement' => $ad]);
    }
}
