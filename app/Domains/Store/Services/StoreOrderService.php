<?php

declare(strict_types=1);

namespace App\Domains\Store\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\AdminAudit\Services\AdminAuditService;
use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\Escrow\Models\EscrowDeposit;
use App\Domains\Escrow\Models\EscrowWalletConfiguration;
use App\Domains\IdentityAccess\Models\StaffUser;
use App\Domains\Ledger\DTOs\LedgerPostingLine;
use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\Services\LedgerService;
use App\Domains\MarketData\Services\MarketDataService;
use App\Domains\P2PMarketplace\Models\P2POrder;
use App\Domains\PaymentVerification\Contracts\PaymentGatewayInterface;
use App\Domains\RiskCompliance\Models\RiskAlert;
use App\Domains\Store\Contracts\StoreProviderInterface;
use App\Domains\Store\DTOs\ProviderPurchaseResult;
use App\Domains\Store\Models\ProviderTransaction;
use App\Domains\Store\Models\StoreOrder;
use App\Domains\Store\Models\StoreProduct;
use App\Domains\Swaps\Models\LiquiditySource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class StoreOrderService
{
    private const string WEI_PER_VERY = '1000000000000000000';

    public function __construct(
        private readonly StoreConfigService $config,
        private readonly StoreProviderInterface $provider,
        private readonly BlockchainGatewayInterface $gateway,
        private readonly LedgerService $ledger,
        private readonly MarketDataService $marketData,
        private readonly AdminAuditService $audit,
        private readonly PaymentGatewayInterface $paymentGateway,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function catalogue(): array
    {
        $settings = $this->config->current();
        $indicativeRate = $this->resolveOptionalHealthyRate();

        $products = StoreProduct::query()
            ->where('is_active', true)
            ->orderBy('category')
            ->orderBy('id')
            ->get()
            ->map(function (StoreProduct $product) use ($settings, $indicativeRate): array {
                return [
                    'id' => $product->id,
                    'code' => $product->code,
                    'provider_code' => $product->provider_code,
                    'category' => $product->category,
                    'name' => $product->name,
                    'description' => $product->description,
                    'country_code' => $product->country_code,
                    'currency_code' => $product->currency_code,
                    'denomination_type' => $product->denomination_type,
                    'min_amount_kobo' => $product->min_amount_kobo,
                    'max_amount_kobo' => $product->max_amount_kobo,
                    'fixed_amount_kobo' => $product->fixed_amount_kobo,
                    'fee_bps' => $settings['fee_bps'],
                    'delivery_expectation' => $product->delivery_expectation,
                    'accepts_very' => $product->accepts_very && $indicativeRate !== null,
                    'accepts_ngn' => $product->accepts_ngn,
                    'indicative_rate_kobo_per_very' => $indicativeRate,
                ];
            })
            ->all();

        return [
            'enabled' => $settings['enabled'],
            'fee_bps' => $settings['fee_bps'],
            'min_kyc_tier' => $settings['min_kyc_tier'],
            'products' => $products,
        ];
    }

    public function createOrder(
        User $user,
        StoreProduct $product,
        int $denominationKobo,
        int $quantity,
        string $paymentMethod,
        string $recipientIdentifier,
        string $idempotencyKey,
    ): StoreOrder {
        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Idempotency key is required to create a store order.'],
            ]);
        }

        $existing = StoreOrder::query()
            ->where('idempotency_key', $trimmedKey)
            ->with('product')
            ->first();

        if ($existing !== null) {
            if ((int) $existing->user_id !== (int) $user->id) {
                throw new HttpException(403, 'Idempotency key belongs to another customer.');
            }

            return $existing;
        }

        $settings = $this->assertStoreOperational($user);

        if (! in_array($paymentMethod, ['very_escrow', 'ngn'], true)) {
            throw ValidationException::withMessages([
                'payment_method' => ['Supported payment methods are very_escrow and ngn.'],
            ]);
        }

        if (! $product->is_active) {
            throw ValidationException::withMessages([
                'product_id' => ['Selected store product is currently unavailable.'],
            ]);
        }

        if ($paymentMethod === 'very_escrow' && ! $product->accepts_very) {
            throw ValidationException::withMessages([
                'payment_method' => ['Selected product does not support VERY checkout.'],
            ]);
        }

        if ($paymentMethod === 'ngn' && ! $product->accepts_ngn) {
            throw ValidationException::withMessages([
                'payment_method' => ['Selected product does not support NGN checkout.'],
            ]);
        }

        $trimmedRecipient = trim($recipientIdentifier);
        $this->assertValidRecipient($product->category, $trimmedRecipient);

        $availability = $this->provider->checkAvailability($product, $denominationKobo);
        if (! $availability->available) {
            throw ValidationException::withMessages([
                'denomination_kobo' => [$availability->reason ?? 'Requested product denomination is unavailable.'],
            ]);
        }

        if ($quantity < 1 || $quantity > 10) {
            throw ValidationException::withMessages([
                'quantity' => ['Quantity must be between 1 and 10.'],
            ]);
        }

        $subtotalKobo = $availability->unitPriceKobo * $quantity;
        $feeKobo = (int) bcdiv(bcmul((string) $subtotalKobo, (string) $settings['fee_bps'], 0), '10000', 0);
        $totalNgnKobo = $subtotalKobo + $feeKobo;

        if ($totalNgnKobo > (int) $settings['max_order_kobo']) {
            throw ValidationException::withMessages([
                'denomination_kobo' => ["Store order total exceeds maximum limit of {$settings['max_order_kobo']} kobo."],
            ]);
        }

        $rateKoboPerVery = null;
        $baseVeryWei = null;
        $suffixWei = null;
        $expectedVeryWei = null;
        $escrowAddress = null;
        $senderLinkedAddress = null;

        if ($paymentMethod === 'very_escrow') {
            $activeWallet = $user->activeWallet;
            if ($activeWallet === null) {
                throw ValidationException::withMessages([
                    'wallet' => ['You must bind an active read-only VeryChain wallet before paying with VERY.'],
                ]);
            }

            $rateKoboPerVery = $this->resolveHealthyRateOrFail();
            $baseVeryWei = bcdiv(bcmul((string) $totalNgnKobo, self::WEI_PER_VERY, 0), (string) $rateKoboPerVery, 0);
            if (bccomp($baseVeryWei, '0', 0) <= 0) {
                throw ValidationException::withMessages([
                    'denomination_kobo' => ['Converted VERY amount must be positive.'],
                ]);
            }

            $senderLinkedAddress = strtolower($activeWallet->address);
            $escrowConfig = EscrowWalletConfiguration::query()->where('is_active', true)->first();
            $escrowAddress = strtolower((string) ($escrowConfig?->address ?? config('venance.escrow.shared_address')));

            [$suffixWei, $expectedVeryWei] = $this->allocateUniqueVeryAmount($baseVeryWei);
        }

        $ttlMinutes = max(5, (int) $settings['payment_ttl_minutes']);

        return DB::transaction(function () use (
            $trimmedKey,
            $user,
            $product,
            $paymentMethod,
            $trimmedRecipient,
            $quantity,
            $availability,
            $subtotalKobo,
            $feeKobo,
            $totalNgnKobo,
            $rateKoboPerVery,
            $baseVeryWei,
            $suffixWei,
            $expectedVeryWei,
            $escrowAddress,
            $senderLinkedAddress,
            $ttlMinutes,
        ): StoreOrder {
            $existingLocked = StoreOrder::query()->where('idempotency_key', $trimmedKey)->first();
            if ($existingLocked !== null) {
                return $existingLocked->load('product');
            }

            $order = StoreOrder::query()->create([
                'reference' => 'STR-'.strtoupper(Str::random(10)),
                'user_id' => $user->id,
                'product_id' => $product->id,
                'category' => $product->category,
                'provider_code' => $product->provider_code,
                'idempotency_key' => $trimmedKey,
                'payment_method' => $paymentMethod,
                'recipient_identifier' => $trimmedRecipient,
                'quantity' => $quantity,
                'denomination_kobo' => $availability->unitPriceKobo,
                'subtotal_kobo' => $subtotalKobo,
                'fee_kobo' => $feeKobo,
                'total_ngn_kobo' => $totalNgnKobo,
                'rate_kobo_per_very' => $rateKoboPerVery,
                'base_very_amount_wei' => $baseVeryWei,
                'unique_suffix_wei' => $suffixWei,
                'expected_very_deposit_wei' => $expectedVeryWei,
                'open_expected_deposit_lock' => $expectedVeryWei,
                'escrow_address' => $escrowAddress,
                'sender_linked_address' => $senderLinkedAddress,
                'status' => 'initiated',
                'payment_deadline_at' => now()->addMinutes($ttlMinutes),
            ]);

            $order->status = 'payment_pending';
            $order->save();

            return $order->load('product');
        });
    }

    public function payWithNgn(
        User $user,
        StoreOrder $order,
        string $idempotencyKey,
        ?string $paymentReference = null,
    ): StoreOrder {
        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Idempotency key is required for NGN checkout confirmation.'],
            ]);
        }

        if ((int) $order->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this store order.');
        }

        $this->assertStoreOperational($user);

        if ($order->payment_method !== 'ngn') {
            throw ValidationException::withMessages([
                'payment_method' => ['This order is configured for VERY escrow deposit, not NGN checkout.'],
            ]);
        }

        // Idempotent replay after payment/processing/fulfilment already started.
        if (in_array($order->status, ['paid', 'processing', 'fulfilled', 'failed', 'refund_pending', 'refunded'], true)) {
            if ($order->payment_reference !== null && $paymentReference !== null && $order->payment_reference === $paymentReference) {
                return $order->load(['product', 'providerTransactions']);
            }
            if ($order->payment_journal_id !== null) {
                return $order->load(['product', 'providerTransactions']);
            }
        }

        $freshCheck = StoreOrder::query()->findOrFail($order->id);
        if ($freshCheck->status === 'payment_pending' && $freshCheck->payment_deadline_at->isPast()) {
            $this->markExpiredAndReleaseLock($freshCheck);

            throw ValidationException::withMessages([
                'order' => ['Store order payment window has expired.'],
            ]);
        }

        $driver = strtolower(PlatformSettingsCatalog::string('payment_gateway_driver', (string) config('venance.payment.gateway_driver', 'sandbox')));
        $resolvedRef = $paymentReference ?: $freshCheck->payment_reference;

        if ($driver === 'paystack') {
            if ($resolvedRef === null || trim($resolvedRef) === '') {
                throw ValidationException::withMessages([
                    'payment_reference' => ['A verified Paystack payment reference is required for NGN checkout.'],
                ]);
            }

            $verified = $this->paymentGateway->verifyTransaction($resolvedRef);
            if (! $verified->verified || $verified->currency !== 'NGN' || $verified->amountKobo !== (int) $freshCheck->total_ngn_kobo) {
                throw ValidationException::withMessages([
                    'payment_reference' => ['Paystack transaction verification failed or amount does not match exact order total.'],
                ]);
            }
            $resolvedRef = $verified->reference;
        }

        $paidOrder = DB::transaction(function () use ($order, $user, $trimmedKey, $resolvedRef): StoreOrder {
            /** @var StoreOrder $locked */
            $locked = StoreOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'payment_pending') {
                return $locked;
            }

            $this->assertSufficientProviderFloat($locked->subtotal_kobo);

            $totalStr = (string) $locked->total_ngn_kobo;
            $journal = $this->ledger->postJournal(
                idempotencyKey: "store_ngn_pay:{$locked->id}:{$trimmedKey}",
                description: "VERY Store NGN payment for order {$locked->reference}",
                lines: [
                    new LedgerPostingLine('store_sales_collections_ngn', EntryDirection::Debit, AssetCode::NGN, $totalStr),
                    new LedgerPostingLine('store_customer_payable_ngn', EntryDirection::Credit, AssetCode::NGN, $totalStr),
                ],
                referenceType: StoreOrder::class,
                referenceId: (string) $locked->id,
                postedByType: User::class,
                postedById: (int) $user->id,
            );

            $locked->status = 'paid';
            $locked->paid_at = now();
            $locked->payment_reference = $resolvedRef ?: 'NGN-PAY-'.strtoupper(Str::random(10));
            $locked->payment_journal_id = $journal->id;
            $locked->save();

            return $locked;
        });

        return $this->dispatchToProvider($paidOrder);
    }

    /**
     * @return array<string, mixed>
     */
    public function initializeNgnPayment(User $user, StoreOrder $order): array
    {
        if ((int) $order->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this store order.');
        }

        $this->assertStoreOperational($user);

        if ($order->payment_method !== 'ngn' || $order->status !== 'payment_pending') {
            throw ValidationException::withMessages([
                'order' => ['Store order is not awaiting NGN payment.'],
            ]);
        }

        if ($order->payment_deadline_at->isPast()) {
            $this->markExpiredAndReleaseLock($order);
            throw ValidationException::withMessages(['order' => ['Store order payment window has expired.']]);
        }

        $reference = $order->payment_reference ?: 'PSK-STR-'.$order->id.'-'.strtoupper(Str::random(6));
        $email = $user->recovery_email ?: "customer-{$user->id}@venance.ng";

        $init = $this->paymentGateway->initializeTransaction(
            email: $email,
            amountKobo: (int) $order->total_ngn_kobo,
            reference: $reference,
            metadata: [
                'domain' => 'store_order',
                'store_order_id' => $order->id,
                'user_id' => $user->id,
            ],
        );

        $order->payment_reference = $init->reference;
        $order->save();

        return [
            'reference' => $init->reference,
            'authorization_url' => $init->authorizationUrl,
            'access_code' => $init->accessCode,
            'amount_kobo' => $order->total_ngn_kobo,
            'provider' => $init->provider,
        ];
    }

    public function submitVeryDepositHash(User $user, StoreOrder $order, string $rawTxHash): StoreOrder
    {
        if ((int) $order->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this store order.');
        }

        $this->assertStoreOperational($user);

        if ($order->payment_method !== 'very_escrow') {
            throw ValidationException::withMessages([
                'payment_method' => ['This order is configured for NGN checkout, not VERY escrow deposit.'],
            ]);
        }

        $txHash = strtolower(trim($rawTxHash));
        if (! preg_match('/^0x[0-9a-f]{64}$/', $txHash)) {
            throw ValidationException::withMessages([
                'tx_hash' => ['Provide a valid 66-character VeryChain transaction hash (0x...).'],
            ]);
        }

        // Reject tx_hash already claimed on P2P escrow_deposits OR another store order!
        $inP2P = EscrowDeposit::query()->where('tx_hash', $txHash)->exists();
        $inOtherStore = StoreOrder::query()
            ->where('deposit_tx_hash', $txHash)
            ->where('id', '!=', $order->id)
            ->exists();

        if ($inP2P || $inOtherStore) {
            RiskAlert::query()->create([
                'user_id' => $user->id,
                'alert_type' => 'duplicate_tx_hash_attempt',
                'severity' => 'high',
                'status' => 'open',
                'details' => [
                    'tx_hash' => $txHash,
                    'store_order_id' => $order->id,
                    'store_order_reference' => $order->reference,
                ],
            ]);

            throw ValidationException::withMessages([
                'tx_hash' => ['This transaction hash is already allocated to another order.'],
            ]);
        }

        $freshOrder = StoreOrder::query()->findOrFail($order->id);
        if (in_array($freshOrder->status, ['paid', 'processing', 'fulfilled', 'failed', 'refund_pending', 'refunded'], true)) {
            return $freshOrder->load(['product', 'providerTransactions']);
        }

        if ($freshOrder->status === 'payment_pending' && $freshOrder->payment_deadline_at->isPast()) {
            $this->markExpiredAndReleaseLock($freshOrder);

            throw ValidationException::withMessages([
                'order' => ['Store order payment window has expired.'],
            ]);
        }

        $chainTx = $this->gateway->getTransactionDetails($txHash);
        if ($chainTx === null) {
            throw ValidationException::withMessages([
                'tx_hash' => ['Transaction not yet found on VeryChain RPC; retry once broadcast and mined.'],
            ]);
        }

        $requiredChainId = PlatformSettingsCatalog::int('verychain_chain_id', (int) config('verychain.chain_id', 4613));
        if ($chainTx->chainId !== $requiredChainId) {
            throw ValidationException::withMessages([
                'tx_hash' => ["Chain mismatch: expected Chain ID {$requiredChainId}."],
            ]);
        }

        if ($chainTx->receiptSucceeded !== true) {
            throw ValidationException::withMessages([
                'tx_hash' => ['On-chain VeryChain transaction failed execution or receipt is pending.'],
            ]);
        }

        if (strtolower((string) ($chainTx->toAddress ?? '')) !== strtolower((string) $freshOrder->escrow_address)) {
            throw ValidationException::withMessages([
                'tx_hash' => ['Transaction recipient does not match the shared escrow address.'],
            ]);
        }

        if (strtolower($chainTx->fromAddress) !== strtolower((string) $freshOrder->sender_linked_address)) {
            RiskAlert::query()->create([
                'user_id' => $user->id,
                'alert_type' => 'store_wrong_sender_deposit',
                'severity' => 'high',
                'status' => 'open',
                'details' => [
                    'store_order_id' => $freshOrder->id,
                    'tx_hash' => $txHash,
                    'expected_from' => $freshOrder->sender_linked_address,
                    'actual_from' => $chainTx->fromAddress,
                ],
            ]);

            throw ValidationException::withMessages([
                'tx_hash' => ['Deposit sender address does not match your linked VeryChain wallet.'],
            ]);
        }

        $expectedWei = $this->normalizeInt((string) $freshOrder->expected_very_deposit_wei);
        $actualWei = $chainTx->value->toWei();
        if (bccomp($actualWei, $expectedWei, 0) !== 0) {
            RiskAlert::query()->create([
                'user_id' => $user->id,
                'alert_type' => 'store_wrong_amount_deposit',
                'severity' => 'medium',
                'status' => 'open',
                'details' => [
                    'store_order_id' => $freshOrder->id,
                    'tx_hash' => $txHash,
                    'expected_wei' => $expectedWei,
                    'actual_wei' => $actualWei,
                ],
            ]);

            throw ValidationException::withMessages([
                'tx_hash' => ["Deposit amount mismatch: expected exact order total {$expectedWei} wei."],
            ]);
        }

        $requiredConfirmations = max(1, PlatformSettingsCatalog::int('verychain_confirmations_required', (int) config('verychain.confirmations_required', 12)));
        if ($chainTx->confirmations < $requiredConfirmations) {
            throw ValidationException::withMessages([
                'tx_hash' => ["Transaction has {$chainTx->confirmations} confirmations; {$requiredConfirmations} required."],
            ]);
        }

        $paidOrder = DB::transaction(function () use ($freshOrder, $user, $txHash, $expectedWei): StoreOrder {
            /** @var StoreOrder $locked */
            $locked = StoreOrder::query()->whereKey($freshOrder->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'payment_pending') {
                return $locked;
            }

            $this->assertSufficientProviderFloat($locked->subtotal_kobo);

            $journal = $this->ledger->postJournal(
                idempotencyKey: "store_very_pay:{$locked->id}:{$txHash}",
                description: "VERY Store on-chain escrow deposit for {$locked->reference}",
                lines: [
                    new LedgerPostingLine('store_escrow_asset_very', EntryDirection::Debit, AssetCode::VERY, $expectedWei),
                    new LedgerPostingLine('store_very_escrow_liability', EntryDirection::Credit, AssetCode::VERY, $expectedWei),
                ],
                referenceType: StoreOrder::class,
                referenceId: (string) $locked->id,
                postedByType: User::class,
                postedById: (int) $user->id,
            );

            $locked->deposit_tx_hash = $txHash;
            $locked->open_expected_deposit_lock = null;
            $locked->status = 'paid';
            $locked->paid_at = now();
            $locked->payment_journal_id = $journal->id;
            $locked->save();

            return $locked;
        });

        return $this->dispatchToProvider($paidOrder);
    }

    public function dispatchToProvider(StoreOrder $order): StoreOrder
    {
        /** @var StoreOrder $fresh */
        $fresh = StoreOrder::query()->with('product')->findOrFail($order->id);

        if ($fresh->status === 'fulfilled' || $fresh->status === 'refunded' || $fresh->status === 'refund_pending') {
            return $fresh->load(['product', 'providerTransactions']);
        }

        $existingSuccess = ProviderTransaction::query()
            ->where('order_id', $fresh->id)
            ->where('status', 'succeeded')
            ->first();

        if ($existingSuccess !== null) {
            return $fresh->load(['product', 'providerTransactions']);
        }

        $purchaseIdempotencyKey = "store_purchase:{$fresh->id}";
        $existingPurchaseTx = ProviderTransaction::query()
            ->where('idempotency_key', $purchaseIdempotencyKey)
            ->first();

        if ($existingPurchaseTx !== null) {
            // Purchase call already attempted (e.g. previous timeout): query status instead of double-charging!
            return $this->reconcileTimeoutTransaction($fresh);
        }

        $tx = DB::transaction(function () use ($fresh, $purchaseIdempotencyKey): ProviderTransaction {
            /** @var StoreOrder $locked */
            $locked = StoreOrder::query()->whereKey($fresh->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'paid') {
                $locked->status = 'processing';
                $locked->save();
            }

            $requestRef = $locked->provider_code === 'vtpass'
                ? now('Africa/Lagos')->format('YmdHi').str_replace('-', '', $locked->reference).'P1'
                : $locked->reference.'-P1';

            return ProviderTransaction::query()->create([
                'order_id' => $locked->id,
                'provider_code' => $locked->provider_code,
                'operation' => 'purchase',
                'request_reference' => $requestRef,
                'idempotency_key' => $purchaseIdempotencyKey,
                'status' => 'pending',
                'amount_kobo' => $locked->subtotal_kobo,
                'request_payload' => [
                    'product_code' => $locked->product->code,
                    'recipient' => $locked->recipient_identifier,
                    'amount_kobo' => $locked->subtotal_kobo,
                ],
                'attempt_number' => 1,
            ]);
        });

        $result = $this->provider->purchase($fresh, $fresh->product, $tx->request_reference);

        return $this->applyProviderResult($fresh, $tx, $result);
    }

    public function reconcileTimeoutTransaction(StoreOrder $order): StoreOrder
    {
        $tx = ProviderTransaction::query()
            ->where('order_id', $order->id)
            ->orderByDesc('id')
            ->first();

        if ($tx === null) {
            return $order->load(['product', 'providerTransactions']);
        }

        if ($tx->status === 'succeeded' || in_array($order->status, ['fulfilled', 'refund_pending', 'refunded'], true)) {
            return $order->load(['product', 'providerTransactions']);
        }

        $result = $this->provider->queryTransaction($tx, $order);

        return $this->applyProviderResult($order, $tx, $result);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhookCallback(string $providerCode, array $payload): StoreOrder
    {
        $reqRef = isset($payload['request_reference']) ? (string) $payload['request_reference'] : null;
        $providerTxId = isset($payload['provider_transaction_id']) ? (string) $payload['provider_transaction_id'] : null;

        $tx = ProviderTransaction::query()
            ->where('provider_code', strtolower(trim($providerCode)))
            ->when($reqRef !== null, fn ($q) => $q->where('request_reference', $reqRef))
            ->when($reqRef === null && $providerTxId !== null, fn ($q) => $q->where('provider_transaction_id', $providerTxId))
            ->firstOrFail();

        $order = StoreOrder::query()->with('product')->findOrFail($tx->order_id);

        if (in_array($order->status, ['fulfilled', 'refund_pending', 'refunded'], true)) {
            // Strictly idempotent: duplicate provider callbacks NEVER double-fulfil or double-refund.
            return $order->load(['product', 'providerTransactions']);
        }

        $incomingStatus = strtolower((string) ($payload['status'] ?? 'pending'));
        $mappedStatus = match ($incomingStatus) {
            'succeeded', 'delivered', 'successful', 'completed' => 'succeeded',
            'failed', 'reversed' => 'failed',
            default => 'timeout',
        };

        $result = new ProviderPurchaseResult(
            status: $mappedStatus,
            providerTransactionId: $providerTxId ?: $tx->provider_transaction_id,
            httpStatus: 200,
            rawPayload: $payload,
            errorMessage: $mappedStatus === 'failed' ? (string) ($payload['reason'] ?? 'Provider reported failure via webhook.') : null,
            receiptData: $mappedStatus === 'succeeded' ? ($payload['receipt'] ?? ['delivered_at' => now()->toIso8601String()]) : null,
        );

        return $this->applyProviderResult($order, $tx, $result);
    }

    public function processRefund(
        StoreOrder $order,
        StaffUser $staff,
        string $reason,
        string $idempotencyKey,
        ?Request $request = null,
    ): StoreOrder {
        return DB::transaction(function () use ($order, $staff, $reason, $idempotencyKey, $request): StoreOrder {
            /** @var StoreOrder $locked */
            $locked = StoreOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'refunded') {
                return $locked->load(['product', 'providerTransactions']);
            }

            if (! in_array($locked->status, ['refund_pending', 'failed'], true)) {
                throw ValidationException::withMessages([
                    'order' => ["Store order in status {$locked->status} cannot be refunded."],
                ]);
            }

            $before = ['status' => $locked->status];

            if ($locked->payment_method === 'ngn') {
                $totalStr = (string) $locked->total_ngn_kobo;
                $lines = [
                    new LedgerPostingLine('store_refund_payable_ngn', EntryDirection::Debit, AssetCode::NGN, $totalStr),
                    new LedgerPostingLine('store_sales_collections_ngn', EntryDirection::Credit, AssetCode::NGN, $totalStr),
                ];
            } else {
                $expectedWei = $this->normalizeInt((string) $locked->expected_very_deposit_wei);
                $lines = [
                    new LedgerPostingLine('store_refund_payable_very', EntryDirection::Debit, AssetCode::VERY, $expectedWei),
                    new LedgerPostingLine('store_escrow_asset_very', EntryDirection::Credit, AssetCode::VERY, $expectedWei),
                ];
            }

            $journal = $this->ledger->postJournal(
                idempotencyKey: "store_refund_payout:{$locked->id}:{$idempotencyKey}",
                description: "VERY Store refund settled for {$locked->reference}: {$reason}",
                lines: $lines,
                referenceType: StoreOrder::class,
                referenceId: (string) $locked->id,
                postedByType: StaffUser::class,
                postedById: (int) $staff->id,
            );

            $locked->status = 'refunded';
            $locked->refunded_at = now();
            $locked->refund_journal_id = $journal->id;
            $locked->save();

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: 'store.order_refunded',
                targetType: StoreOrder::class,
                targetId: $locked->id,
                reason: $reason,
                beforeState: $before,
                afterState: ['status' => 'refunded', 'refund_journal_id' => $journal->id],
                request: $request,
            );

            return $locked->load(['product', 'providerTransactions']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function adjustProviderFloat(
        string $operation,
        int $amountKobo,
        StaffUser $staff,
        string $reason,
        string $idempotencyKey,
        ?Request $request = null,
    ): array {
        if (! in_array($operation, ['deposit', 'withdraw'], true) || $amountKobo <= 0) {
            throw ValidationException::withMessages([
                'operation' => ['Specify deposit or withdraw with positive amount_kobo.'],
            ]);
        }

        return DB::transaction(function () use ($operation, $amountKobo, $staff, $reason, $idempotencyKey, $request): array {
            $floatAccount = LedgerAccount::query()
                ->where('code', 'store_provider_float_ngn')
                ->lockForUpdate()
                ->firstOrFail();

            $currentFloat = $this->normalizeInt((string) $floatAccount->balance_base_units);
            $amountStr = (string) $amountKobo;

            if ($operation === 'withdraw' && bccomp($currentFloat, $amountStr, 0) < 0) {
                throw ValidationException::withMessages([
                    'amount_kobo' => ['Insufficient store VAS provider float balance for withdrawal.'],
                ]);
            }

            $lines = $operation === 'deposit'
                ? [
                    new LedgerPostingLine('store_provider_float_ngn', EntryDirection::Debit, AssetCode::NGN, $amountStr),
                    new LedgerPostingLine('store_float_capital_ngn', EntryDirection::Credit, AssetCode::NGN, $amountStr),
                ]
                : [
                    new LedgerPostingLine('store_float_capital_ngn', EntryDirection::Debit, AssetCode::NGN, $amountStr),
                    new LedgerPostingLine('store_provider_float_ngn', EntryDirection::Credit, AssetCode::NGN, $amountStr),
                ];

            $journal = $this->ledger->postJournal(
                idempotencyKey: "store_float:{$operation}:{$idempotencyKey}",
                description: "VERY Store VAS provider float {$operation}: {$reason}",
                lines: $lines,
                referenceType: LedgerAccount::class,
                referenceId: (string) $floatAccount->id,
                postedByType: StaffUser::class,
                postedById: (int) $staff->id,
            );

            $floatAccount->refresh();
            $afterBalance = $this->normalizeInt((string) $floatAccount->balance_base_units);

            $this->audit->record(
                actorType: StaffUser::class,
                actorId: (int) $staff->id,
                action: "store.float_{$operation}",
                targetType: LedgerAccount::class,
                targetId: $floatAccount->code,
                reason: $reason,
                beforeState: ['balance_kobo' => $currentFloat],
                afterState: ['balance_kobo' => $afterBalance, 'journal_id' => $journal->id],
                request: $request,
            );

            return [
                'account_code' => $floatAccount->code,
                'balance_kobo' => $afterBalance,
                'journal_id' => $journal->id,
            ];
        });
    }

    public function expireUnpaidOrders(): int
    {
        $expiredIds = StoreOrder::query()
            ->where('status', 'payment_pending')
            ->where('payment_deadline_at', '<=', now())
            ->pluck('id');

        $count = 0;
        foreach ($expiredIds as $id) {
            $order = StoreOrder::query()->find($id);
            if ($order !== null && $this->markExpiredAndReleaseLock($order)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function reconcile(): array
    {
        $codes = [
            'store_provider_float_ngn',
            'store_float_capital_ngn',
            'store_sales_collections_ngn',
            'store_customer_payable_ngn',
            'store_fee_revenue_ngn',
            'store_refund_payable_ngn',
            'store_escrow_asset_very',
            'store_very_escrow_liability',
            'store_very_settlement_clearing',
            'store_very_ngn_cost_clearing',
            'store_fee_revenue_very',
            'store_refund_payable_very',
        ];

        $accounts = LedgerAccount::query()
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');

        $bal = fn (string $code): string => $accounts->has($code)
            ? $this->normalizeInt((string) $accounts->get($code)->balance_base_units)
            : '0';

        $pendingNgnOrders = (string) StoreOrder::query()
            ->where('payment_method', 'ngn')
            ->whereIn('status', ['paid', 'processing'])
            ->sum('total_ngn_kobo');

        $pendingNgnRefunds = (string) StoreOrder::query()
            ->where('payment_method', 'ngn')
            ->whereNotNull('payment_journal_id')
            ->whereIn('status', ['failed', 'refund_pending'])
            ->sum('total_ngn_kobo');

        $pendingVeryLiability = StoreOrder::query()
            ->where('payment_method', 'very_escrow')
            ->whereIn('status', ['paid', 'processing'])
            ->pluck('expected_very_deposit_wei')
            ->reduce(fn (string $carry, mixed $v): string => bcadd($carry, $this->normalizeInt((string) $v), 0), '0');

        $pendingVeryRefunds = StoreOrder::query()
            ->where('payment_method', 'very_escrow')
            ->whereNotNull('payment_journal_id')
            ->whereIn('status', ['failed', 'refund_pending'])
            ->pluck('expected_very_deposit_wei')
            ->reduce(fn (string $carry, mixed $v): string => bcadd($carry, $this->normalizeInt((string) $v), 0), '0');

        return [
            'reconciled' => bccomp($bal('store_customer_payable_ngn'), $pendingNgnOrders, 0) === 0
                && bccomp($bal('store_refund_payable_ngn'), $pendingNgnRefunds, 0) === 0
                && bccomp($bal('store_very_escrow_liability'), $pendingVeryLiability, 0) === 0
                && bccomp($bal('store_refund_payable_very'), $pendingVeryRefunds, 0) === 0,
            'balances' => [
                'provider_float_ngn_kobo' => $bal('store_provider_float_ngn'),
                'sales_collections_ngn_kobo' => $bal('store_sales_collections_ngn'),
                'customer_payable_ngn_kobo' => $bal('store_customer_payable_ngn'),
                'refund_payable_ngn_kobo' => $bal('store_refund_payable_ngn'),
                'fee_revenue_ngn_kobo' => $bal('store_fee_revenue_ngn'),
                'escrow_asset_very_wei' => $bal('store_escrow_asset_very'),
                'very_escrow_liability_wei' => $bal('store_very_escrow_liability'),
                'refund_payable_very_wei' => $bal('store_refund_payable_very'),
                'fee_revenue_very_wei' => $bal('store_fee_revenue_very'),
            ],
            'checked_at' => now()->toIso8601String(),
        ];
    }

    private function applyProviderResult(
        StoreOrder $order,
        ProviderTransaction $tx,
        ProviderPurchaseResult $result,
    ): StoreOrder {
        return DB::transaction(function () use ($order, $tx, $result): StoreOrder {
            /** @var StoreOrder $lockedOrder */
            $lockedOrder = StoreOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            /** @var ProviderTransaction $lockedTx */
            $lockedTx = ProviderTransaction::query()->whereKey($tx->id)->lockForUpdate()->firstOrFail();

            if (in_array($lockedOrder->status, ['fulfilled', 'refund_pending', 'refunded'], true)) {
                return $lockedOrder->load(['product', 'providerTransactions']);
            }

            $lockedTx->http_status = $result->httpStatus;
            $lockedTx->response_payload = $result->rawPayload;
            $lockedTx->responded_at = now();
            if ($result->providerTransactionId !== null && $result->providerTransactionId !== '') {
                $lockedTx->provider_transaction_id = $result->providerTransactionId;
            }

            if ($result->status === 'succeeded') {
                $lockedTx->status = 'succeeded';
                $lockedTx->error_message = null;
                $lockedTx->save();

                $journal = $this->postFulfilmentJournal($lockedOrder);

                $lockedOrder->status = 'fulfilled';
                $lockedOrder->provider_reference = $lockedTx->provider_transaction_id ?: $lockedTx->request_reference;
                $lockedOrder->fulfilment_journal_id = $journal->id;
                $lockedOrder->fulfilled_at = now();
                $lockedOrder->receipt_payload = [
                    'order_reference' => $lockedOrder->reference,
                    'product_code' => $lockedOrder->product->code,
                    'product_name' => $lockedOrder->product->name,
                    'recipient_identifier' => $lockedOrder->recipient_identifier,
                    'payment_method' => $lockedOrder->payment_method,
                    'subtotal_kobo' => $lockedOrder->subtotal_kobo,
                    'fee_kobo' => $lockedOrder->fee_kobo,
                    'total_ngn_kobo' => $lockedOrder->total_ngn_kobo,
                    'expected_very_deposit_wei' => $lockedOrder->expected_very_deposit_wei,
                    'provider_reference' => $lockedOrder->provider_reference,
                    'provider_receipt' => $result->receiptData,
                ];
                $lockedOrder->save();
            } elseif ($result->status === 'failed') {
                $lockedTx->status = 'failed';
                $lockedTx->error_message = $result->errorMessage ?? 'Provider transaction failed.';
                $lockedTx->save();

                $this->postRefundAccrualJournal($lockedOrder);

                $lockedOrder->status = 'refund_pending';
                $lockedOrder->failed_at = now();
                $lockedOrder->failure_reason = $lockedTx->error_message;
                $lockedOrder->save();
            } else {
                // Provider timed out or remained pending: stay in processing until requery or webhook.
                $lockedTx->status = 'timeout';
                $lockedTx->error_message = $result->errorMessage ?? 'Provider timeout awaiting status verification.';
                $lockedTx->save();

                if ($lockedOrder->status !== 'processing') {
                    $lockedOrder->status = 'processing';
                    $lockedOrder->save();
                }
            }

            return $lockedOrder->load(['product', 'providerTransactions']);
        });
    }

    private function postFulfilmentJournal(StoreOrder $order)
    {
        if ($order->payment_method === 'ngn') {
            $subtotal = (string) $order->subtotal_kobo;
            $fee = (string) $order->fee_kobo;
            $total = (string) $order->total_ngn_kobo;

            $lines = [
                new LedgerPostingLine('store_customer_payable_ngn', EntryDirection::Debit, AssetCode::NGN, $total),
                new LedgerPostingLine('store_provider_float_ngn', EntryDirection::Credit, AssetCode::NGN, $subtotal),
            ];

            if (bccomp($fee, '0', 0) > 0) {
                $lines[] = new LedgerPostingLine('store_fee_revenue_ngn', EntryDirection::Credit, AssetCode::NGN, $fee);
            }

            return $this->ledger->postJournal(
                idempotencyKey: "store_fulfil:{$order->id}",
                description: "VERY Store NGN fulfilment for {$order->reference}",
                lines: $lines,
                referenceType: StoreOrder::class,
                referenceId: (string) $order->id,
                postedByType: User::class,
                postedById: (int) $order->user_id,
            );
        }

        $expectedWei = $this->normalizeInt((string) $order->expected_very_deposit_wei);
        $feeWei = $order->total_ngn_kobo > 0
            ? bcdiv(bcmul($expectedWei, (string) $order->fee_kobo, 0), (string) $order->total_ngn_kobo, 0)
            : '0';
        $settlementWei = bcsub($expectedWei, $feeWei, 0);
        $subtotalKobo = (string) $order->subtotal_kobo;

        $lines = [
            new LedgerPostingLine('store_very_escrow_liability', EntryDirection::Debit, AssetCode::VERY, $expectedWei),
            new LedgerPostingLine('store_very_settlement_clearing', EntryDirection::Credit, AssetCode::VERY, $settlementWei),
            new LedgerPostingLine('store_very_ngn_cost_clearing', EntryDirection::Debit, AssetCode::NGN, $subtotalKobo),
            new LedgerPostingLine('store_provider_float_ngn', EntryDirection::Credit, AssetCode::NGN, $subtotalKobo),
        ];

        if (bccomp($feeWei, '0', 0) > 0) {
            $lines[] = new LedgerPostingLine('store_fee_revenue_very', EntryDirection::Credit, AssetCode::VERY, $feeWei);
        }

        return $this->ledger->postJournal(
            idempotencyKey: "store_fulfil:{$order->id}",
            description: "VERY Store VERY-escrow fulfilment for {$order->reference}",
            lines: $lines,
            referenceType: StoreOrder::class,
            referenceId: (string) $order->id,
            postedByType: User::class,
            postedById: (int) $order->user_id,
        );
    }

    private function postRefundAccrualJournal(StoreOrder $order)
    {
        if ($order->payment_method === 'ngn') {
            $total = (string) $order->total_ngn_kobo;

            return $this->ledger->postJournal(
                idempotencyKey: "store_refund_accrual:{$order->id}",
                description: "VERY Store refund accrual for failed order {$order->reference}",
                lines: [
                    new LedgerPostingLine('store_customer_payable_ngn', EntryDirection::Debit, AssetCode::NGN, $total),
                    new LedgerPostingLine('store_refund_payable_ngn', EntryDirection::Credit, AssetCode::NGN, $total),
                ],
                referenceType: StoreOrder::class,
                referenceId: (string) $order->id,
                postedByType: User::class,
                postedById: (int) $order->user_id,
            );
        }

        $expectedWei = $this->normalizeInt((string) $order->expected_very_deposit_wei);

        return $this->ledger->postJournal(
            idempotencyKey: "store_refund_accrual:{$order->id}",
            description: "VERY Store VERY refund accrual for failed order {$order->reference}",
            lines: [
                new LedgerPostingLine('store_very_escrow_liability', EntryDirection::Debit, AssetCode::VERY, $expectedWei),
                new LedgerPostingLine('store_refund_payable_very', EntryDirection::Credit, AssetCode::VERY, $expectedWei),
            ],
            referenceType: StoreOrder::class,
            referenceId: (string) $order->id,
            postedByType: User::class,
            postedById: (int) $order->user_id,
        );
    }

    private function markExpiredAndReleaseLock(StoreOrder $order): bool
    {
        return DB::transaction(function () use ($order): bool {
            /** @var StoreOrder|null $locked */
            $locked = StoreOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'payment_pending' || ! $locked->payment_deadline_at->isPast()) {
                return false;
            }

            $locked->status = 'failed';
            $locked->failed_at = now();
            $locked->failure_reason = 'Payment window expired before settlement.';
            $locked->open_expected_deposit_lock = null;
            $locked->save();

            return true;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function assertStoreOperational(User $user): array
    {
        if (SystemSetting::getBool('emergency_pause', (bool) config('venance.emergency_pause', false))) {
            throw new HttpException(503, 'Platform operations are currently paused for maintenance.');
        }

        $settings = $this->config->current();
        if (! (bool) $settings['enabled']) {
            throw new HttpException(503, 'VERY Store checkout is launching soon. You can browse available products in the meantime.');
        }

        if ((int) $user->kyc_tier < (int) $settings['min_kyc_tier']) {
            throw new HttpException(
                403,
                "Minimum KYC tier {$settings['min_kyc_tier']} is required to place VERY Store orders.",
            );
        }

        return $settings;
    }

    private function assertValidRecipient(string $category, string $recipient): void
    {
        if (in_array($category, ['airtime', 'data'], true)) {
            if (! preg_match('/^(?:\+?234|0)[789]\d{9}$/', $recipient)) {
                throw ValidationException::withMessages([
                    'recipient_identifier' => ['Provide a valid Nigerian mobile number (e.g. 08012345678 or +2348012345678).'],
                ]);
            }

            return;
        }

        if (mb_strlen($recipient) < 4 || mb_strlen($recipient) > 160) {
            throw ValidationException::withMessages([
                'recipient_identifier' => ['Provide a valid recipient email or delivery identifier.'],
            ]);
        }
    }

    private function assertSufficientProviderFloat(int $requiredKobo): void
    {
        $floatAccount = LedgerAccount::query()
            ->where('code', 'store_provider_float_ngn')
            ->lockForUpdate()
            ->first();

        $balance = $floatAccount ? $this->normalizeInt((string) $floatAccount->balance_base_units) : '0';
        if (bccomp($balance, (string) $requiredKobo, 0) < 0) {
            throw ValidationException::withMessages([
                'float' => ['Store VAS provider NGN float is currently insufficient to fulfil this order.'],
            ]);
        }
    }

    private function resolveOptionalHealthyRate(): ?int
    {
        $snapshot = $this->marketData->getCachedIndicators('24h');
        if (isset($snapshot['median_price_kobo']) && $snapshot['median_price_kobo'] !== null && (int) ($snapshot['trade_count'] ?? 0) >= 3) {
            return (int) $snapshot['median_price_kobo'];
        }

        $source = LiquiditySource::query()
            ->where('is_active', true)
            ->whereNotNull('indicative_rate_kobo_per_very')
            ->orderBy('id')
            ->first();

        return $source?->indicative_rate_kobo_per_very ? (int) $source->indicative_rate_kobo_per_very : null;
    }

    private function resolveHealthyRateOrFail(): int
    {
        $rate = $this->resolveOptionalHealthyRate();
        if ($rate === null || $rate <= 0) {
            throw ValidationException::withMessages([
                'payment_method' => ['No healthy VERY/NGN market or swap rate is currently available for VERY checkout.'],
            ]);
        }

        return $rate;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function allocateUniqueVeryAmount(string $baseVeryWei): array
    {
        for ($i = 0; $i < 25; $i++) {
            $suffix = (string) random_int(1000, 999999);
            $candidate = bcadd($baseVeryWei, $suffix, 0);

            $usedInP2P = P2POrder::query()->where('open_expected_deposit_lock', $candidate)->exists();
            $usedInStore = StoreOrder::query()->where('open_expected_deposit_lock', $candidate)->exists();

            if (! $usedInP2P && ! $usedInStore) {
                return [$suffix, $candidate];
            }
        }

        throw ValidationException::withMessages([
            'order' => ['Unable to allocate unique escrow deposit amount; retry checkout.'],
        ]);
    }

    private function normalizeInt(string $numeric): string
    {
        if (str_contains($numeric, '.')) {
            $numeric = explode('.', $numeric, 2)[0];
        }

        return $numeric === '' ? '0' : $numeric;
    }
}
