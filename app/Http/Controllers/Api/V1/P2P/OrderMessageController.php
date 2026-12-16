<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\P2P;

use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Models\P2POrderMessage;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OrderMessageController extends Controller
{
    public function index(Request $request, P2POrder $order): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        if (! in_array((int) $user->id, [(int) $order->maker_id, (int) $order->taker_id], true)) {
            return response()->json(['message' => 'Order not found.'], Response::HTTP_NOT_FOUND);
        }

        $messages = P2POrderMessage::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();

        return response()->json(['messages' => $messages]);
    }

    public function store(Request $request, P2POrder $order): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        if (! in_array((int) $user->id, [(int) $order->maker_id, (int) $order->taker_id], true)) {
            return response()->json(['message' => 'Order not found.'], Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2000'],
        ]);

        $message = P2POrderMessage::query()->create([
            'order_id' => $order->id,
            'sender_type' => User::class,
            'sender_id' => $user->id,
            'body' => trim($validated['body']),
            'created_at' => now(),
        ]);

        return response()->json(['message' => $message], Response::HTTP_CREATED);
    }
}
