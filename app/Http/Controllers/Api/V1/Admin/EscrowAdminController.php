<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Disputes\Models\Dispute;
use App\Domains\Disputes\Services\DisputeService;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Models\EscrowRefund;
use App\Domains\Escrow\Models\EscrowRelease;
use App\Domains\Escrow\Services\EscrowReconciliationService;
use App\Domains\Escrow\Services\EscrowRefundService;
use App\Domains\Escrow\Services\EscrowReleaseService;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EscrowAdminController extends Controller
{
    public function __construct(
        private readonly EscrowReconciliationService $reconciliation,
        private readonly EscrowReleaseService $releaseService,
        private readonly EscrowRefundService $refundService,
        private readonly DisputeService $disputeService,
    ) {
    }

    public function exceptions(): JsonResponse
    {
        $items = EscrowDeposit::query()
            ->where('status', 'exception')
            ->with('blockchainTransaction')
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($items);
    }

    public function releases(): JsonResponse
    {
        $items = EscrowRelease::query()
            ->with('order:id,reference,status,buyer_destination_address')
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($items);
    }

    public function refunds(): JsonResponse
    {
        $items = EscrowRefund::query()
            ->with('order:id,reference,status', 'deposit:id,tx_hash,amount_wei,status')
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($items);
    }

    public function disputes(): JsonResponse
    {
        $items = Dispute::query()
            ->with('order:id,reference,status,expected_deposit_wei,fiat_amount_kobo')
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($items);
    }

    public function reconcile(): JsonResponse
    {
        return response()->json($this->reconciliation->reconcile());
    }

    public function approveRelease(Request $request, EscrowRelease $release): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $updated = $this->releaseService->approveHighValueRelease($release, $staff);

        return response()->json(['release' => $updated]);
    }

    public function initiateRefund(Request $request, EscrowDeposit $deposit): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'deduct_gas' => ['sometimes', 'boolean'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $key = (string) ($request->header('X-Idempotency-Key') ?: "staff_refund:{$deposit->id}");

        $refund = $this->refundService->initiateAndExecuteRefund(
            deposit: $deposit,
            staff: $staff,
            reason: $validated['reason'],
            idempotencyKey: $key,
            deductRefundGas: (bool) ($validated['deduct_gas'] ?? false),
        );

        return response()->json(['refund' => $refund]);
    }

    public function approveRefund(Request $request, EscrowRefund $refund): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $updated = $this->refundService->approveHighValueRefund($refund, $staff);

        return response()->json(['refund' => $updated]);
    }

    public function resolveException(Request $request, EscrowDeposit $deposit): JsonResponse
    {
        $validated = $request->validate([
            'resolution' => ['required', Rule::in(['rejected', 'refunded'])],
            'notes' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');

        if ($deposit->status !== 'exception') {
            return response()->json(['message' => 'Deposit is not in exception status.'], 422);
        }

        $deposit->status = $validated['resolution'];
        $deposit->reviewed_by_staff_id = $staff->id;
        $deposit->resolution_notes = $validated['notes'];
        $deposit->save();

        return response()->json(['deposit' => $deposit]);
    }

    public function escalateDispute(Request $request, Dispute $dispute): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        /** @var StaffUser $staff */
        $staff = $request->user('staff');
        $updated = $this->disputeService->escalate($dispute, $staff, $validated['note']);

        return response()->json(['dispute' => $updated]);
    }
}
