<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Domains\EarnLending\Models\Loan;
use App\Domains\EarnLending\Services\CollateralLoanService;
use App\Domains\PaymentVerification\Contracts\PaymentGatewayInterface;
use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Services\StoreOrderService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PaystackWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly StoreOrderService $store,
        private readonly CollateralLoanService $loans,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $signature = (string) $request->header('X-Paystack-Signature', '');
        if (! $this->gateway->verifyWebhookSignature($request->getContent(), $signature)) {
            throw new HttpException(401, 'Invalid Paystack webhook signature.');
        }

        $event = $request->input('event');
        $data = $request->input('data', []);

        if ($event === 'charge.success' && is_array($data)) {
            $reference = (string) ($data['reference'] ?? '');
            $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
            $domain = (string) ($metadata['domain'] ?? '');

            if ($domain === 'store_order' && isset($metadata['store_order_id'])) {
                $order = StoreOrder::query()->find($metadata['store_order_id']);
                $user = $order ? User::query()->find($order->user_id) : null;

                if ($order !== null && $user !== null) {
                    $this->store->payWithNgn(
                        user: $user,
                        order: $order,
                        idempotencyKey: "psk_wh_store_{$order->id}_{$reference}",
                        paymentReference: $reference,
                    );
                }
            } elseif ($domain === 'loan_repayment' && isset($metadata['loan_id'])) {
                $loan = Loan::query()->find($metadata['loan_id']);
                $user = $loan ? User::query()->find($loan->user_id) : null;
                $amountKobo = (int) ($data['amount'] ?? 0);

                if ($loan !== null && $user !== null && $amountKobo > 0) {
                    $this->loans->repayLoan(
                        user: $user,
                        loan: $loan,
                        amountNgnKobo: $amountKobo,
                        idempotencyKey: "psk_wh_repay_{$loan->id}_{$reference}",
                        paymentReference: $reference,
                    );
                }
            }
        }

        return response()->json(['status' => 'acknowledged']);
    }
}
