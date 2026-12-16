<?php

declare(strict_types=1);

namespace App\Domains\Disputes\Services;

use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\Disputes\Models\Dispute;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\P2PMarketplace\Enums\OrderStatus;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\P2PMarketplace\Services\P2POrderService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DisputeService
{
    public function __construct(
        private readonly P2POrderService $orderService,
        private readonly AdminAuditService $audit,
    ) {
    }

    public function open(P2POrder $order, User $actor, string $reasonCode, string $description): Dispute
    {
        if (! in_array((int) $actor->id, [(int) $order->maker_id, (int) $order->taker_id], true)) {
            throw ValidationException::withMessages(['order' => ['Only order participants can open a dispute.']]);
        }

        return DB::transaction(function () use ($order, $actor, $reasonCode, $description): Dispute {
            /** @var P2POrder $locked */
            $locked = P2POrder::query()->lockForUpdate()->findOrFail($order->id);

            $this->orderService->transition(
                $locked,
                OrderStatus::Disputed,
                User::class,
                (int) $actor->id,
                "Dispute opened ({$reasonCode}).",
            );

            return Dispute::query()->create([
                'order_id' => $locked->id,
                'opened_by_user_id' => $actor->id,
                'reason_code' => trim($reasonCode),
                'description' => trim($description),
                'status' => 'open',
            ]);
        });
    }

    public function escalate(Dispute $dispute, StaffUser $officer, string $note): Dispute
    {
        return DB::transaction(function () use ($dispute, $officer, $note): Dispute {
            /** @var Dispute $lockedDispute */
            $lockedDispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            $lockedDispute->assigned_staff_id = $officer->id;
            $lockedDispute->status = 'escalated';
            $lockedDispute->resolution_note = $note;
            $lockedDispute->save();

            /** @var P2POrder $order */
            $order = P2POrder::query()->lockForUpdate()->findOrFail($lockedDispute->order_id);
            if ($order->status === OrderStatus::Disputed) {
                $this->orderService->transition($order, OrderStatus::Escalated, StaffUser::class, (int) $officer->id, $note);
            }

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $officer->id,
                action: 'dispute.escalated',
                targetType: Dispute::class,
                targetId: $lockedDispute->id,
                reason: $note,
            );

            return $lockedDispute;
        });
    }
}
