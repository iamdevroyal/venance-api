<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\P2P;

use App\Domains\Disputes\Services\DisputeService;
use App\Domains\Escrow\Services\EscrowDepositService;
use App\Domains\Escrow\Services\EscrowReleaseService;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2PAdvertisement;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Services\P2POrderService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OrderController extends Controller
{
    public function __construct(
        private readonly P2POrderService $orderService,
        private readonly EscrowDepositService $depositService,
        private readonly EscrowReleaseService $releaseService,
        private readonly DisputeService $disputeService,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $query = P2POrder::query()
            ->where(function ($q) use ($user): void {
                $q->where('maker_id', $user->id)
                    ->orWhere('taker_id', $user->id);
            })
            ->with(['payoutAccount', 'escrowDeposit', 'escrowRelease'])
            ->orderByDesc('id');

        $status = $request->query('status');
        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $orders = $query->limit(50)->get()->map(fn (P2POrder $order): array => $this->formatOrder($order))->values();

        return response()->json(['orders' => $orders]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'advertisement_id' => ['required', 'integer', 'exists:p2p_advertisements,id'],
            'amount_wei' => ['required', 'regex:/^[1-9]\d*$/'],
            'buyer_destination_address' => ['required', 'string', 'max:64'],
            'payout_account_id' => ['nullable', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $ad = P2PAdvertisement::query()->findOrFail($validated['advertisement_id']);

        $order = $this->orderService->createOrder(
            taker: $user,
            ad: $ad,
            baseVeryAmountWei: $validated['amount_wei'],
            buyerDestinationAddress: $validated['buyer_destination_address'],
            takerPayoutAccountId: $validated['payout_account_id'] ?? null,
        );

        $order->load(['payoutAccount', 'escrowDeposit', 'escrowRelease']);

        return response()->json(['order' => $this->formatOrder($order)], Response::HTTP_CREATED);
    }

    public function show(Request $request, P2POrder $order): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        if (! in_array((int) $user->id, [(int) $order->maker_id, (int) $order->taker_id], true)) {
            return response()->json(['message' => 'Order not found.'], Response::HTTP_NOT_FOUND);
        }

        $order->load(['payoutAccount', 'escrowDeposit', 'escrowRelease', 'events']);

        return response()->json(['order' => $this->formatOrder($order)]);
    }

    public function submitDepositHash(Request $request, P2POrder $order): JsonResponse
    {
        $validated = $request->validate([
            'tx_hash' => ['required', 'string', 'max:66'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $deposit = $this->depositService->submitHintAndVerify($order, $user, $validated['tx_hash']);

        return response()->json([
            'deposit' => $deposit,
            'order' => $this->formatOrder($order->fresh(['payoutAccount', 'escrowDeposit', 'escrowRelease'])),
        ]);
    }

    public function cancel(Request $request, P2POrder $order): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');
        $updated = $this->orderService->cancelBeforeDeposit($order, $user);
        $updated->load(['payoutAccount', 'escrowDeposit', 'escrowRelease']);

        return response()->json(['order' => $this->formatOrder($updated)]);
    }

    public function markPaymentSent(Request $request, P2POrder $order): JsonResponse
    {
        $validated = $request->validate([
            'payment_reference' => ['required', 'string', 'max:128'],
            'evidence_path' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        $updated = $this->orderService->markPaymentSent(
            order: $order,
            buyer: $user,
            paymentReference: $validated['payment_reference'],
            evidencePath: $validated['evidence_path'] ?? null,
            notes: $validated['notes'] ?? null,
        );
        $updated->load(['payoutAccount', 'escrowDeposit', 'escrowRelease']);

        return response()->json(['order' => $this->formatOrder($updated)]);
    }

    public function confirmRelease(Request $request, P2POrder $order): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');
        $idempotencyKey = (string) ($request->header('X-Idempotency-Key') ?: "customer_release:{$order->id}:{$user->id}");

        $release = $this->releaseService->confirmPaymentAndRelease(
            order: $order,
            actorType: User::class,
            actorId: (int) $user->id,
            idempotencyKey: $idempotencyKey,
        );

        return response()->json([
            'release' => $release,
            'order' => $this->formatOrder($order->fresh(['payoutAccount', 'escrowDeposit', 'escrowRelease'])),
        ]);
    }

    public function openDispute(Request $request, P2POrder $order): JsonResponse
    {
        $validated = $request->validate([
            'reason_code' => ['required', 'string', 'max:64'],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');
        $dispute = $this->disputeService->open($order, $user, $validated['reason_code'], $validated['description']);

        return response()->json(['dispute' => $dispute], Response::HTTP_CREATED);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrder(P2POrder $order): array
    {
        $settlementUnlocked = in_array($order->status, [
            OrderStatus::EscrowFunded,
            OrderStatus::AwaitingSettlementPayment,
            OrderStatus::PaymentMarkedSent,
            OrderStatus::PaymentUnderVerification,
            OrderStatus::Completed,
            OrderStatus::Disputed,
            OrderStatus::Escalated,
        ], true);

        return [
            'id' => $order->id,
            'reference' => $order->reference,
            'status' => $order->status->value,
            'very_seller_id' => $order->very_seller_id,
            'very_buyer_id' => $order->very_buyer_id,
            'seller_linked_address' => $order->seller_linked_address,
            'buyer_destination_address' => $order->buyer_destination_address,
            'escrow_address' => $order->escrow_address,
            'price_kobo_per_very' => (int) $order->price_kobo_per_very,
            'base_very_amount_wei' => $order->base_very_amount_wei,
            'unique_suffix_wei' => $order->unique_suffix_wei,
            'expected_deposit_wei' => $order->expected_deposit_wei,
            'fiat_amount_kobo' => $order->fiat_amount_kobo,
            'fee_wei' => $order->fee_wei,
            'created_at' => $order->created_at?->toIso8601String(),
            'deposit_deadline_at' => $order->deposit_deadline_at?->toIso8601String(),
            'payment_deadline_at' => $order->payment_deadline_at?->toIso8601String(),
            // NGN payout instructions only unlock once on-chain escrow finality is confirmed.
            'ngn_payout_instructions' => $settlementUnlocked && $order->relationLoaded('payoutAccount') && $order->payoutAccount ? [
                'bank_code' => $order->payoutAccount->bank_code,
                'bank_name' => $order->payoutAccount->bank_name,
                'account_number' => $order->payoutAccount->account_number,
                'account_name' => $order->payoutAccount->account_name,
            ] : null,
            'escrow_deposit' => $order->relationLoaded('escrowDeposit') ? $order->escrowDeposit : null,
            'escrow_release' => $order->relationLoaded('escrowRelease') ? $order->escrowRelease : null,
        ];
    }
}
