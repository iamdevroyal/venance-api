<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\EscrowAdminController;
use App\Http\Controllers\Api\V1\Admin\LendingAdminController;
use App\Http\Controllers\Api\V1\Admin\StaffAuthController;
use App\Http\Controllers\Api\V1\Admin\StaffOperationsController;
use App\Http\Controllers\Api\V1\Admin\StoreAdminController;
use App\Http\Controllers\Api\V1\Admin\SwapAdminController;
use App\Http\Controllers\Api\V1\Auth\CustomerAuthController;
use App\Http\Controllers\Api\V1\Auth\KycController;
use App\Http\Controllers\Api\V1\EarnLending\EarnLendingController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\Market\MarketIndicatorsController;
use App\Http\Controllers\Api\V1\P2P\AdvertisementController;
use App\Http\Controllers\Api\V1\P2P\OrderController;
use App\Http\Controllers\Api\V1\P2P\OrderMessageController;
use App\Http\Controllers\Api\V1\P2P\PayoutAccountController;
use App\Http\Controllers\Api\V1\Store\StoreController;
use App\Http\Controllers\Api\V1\Swaps\SwapController;
use App\Http\Controllers\Api\V1\Wallet\LinkedWalletController;
use App\Http\Controllers\Api\V1\Webhooks\PaystackWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Readiness probe & public read-only market/product/pool feeds
    Route::get('health', [HealthController::class, 'readiness']);
    Route::get('market/indicators', [MarketIndicatorsController::class, 'show']);
    Route::get('market/history', [MarketIndicatorsController::class, 'history']);
    Route::get('p2p/ads', [AdvertisementController::class, 'index']);
    Route::get('swaps/info', [SwapController::class, 'info']);
    Route::get('store/products', [StoreController::class, 'catalogue']);
    Route::get('earn/pools', [EarnLendingController::class, 'pools']);
    Route::post('webhooks/store/{provider}', [StoreController::class, 'webhook'])
        ->middleware('throttle:webhook-inbound');
    Route::post('webhooks/paystack', [PaystackWebhookController::class, 'handle'])
        ->middleware('throttle:webhook-inbound');

    // Public customer auth routes (rate-limited)
    Route::prefix('auth')->group(function (): void {
        Route::get('config', [CustomerAuthController::class, 'config']);
        Route::post('otp/request', [CustomerAuthController::class, 'requestOtp'])
            ->middleware('throttle:otp');
        Route::post('register', [CustomerAuthController::class, 'register'])
            ->middleware('throttle:auth-login');
        Route::post('login', [CustomerAuthController::class, 'login'])
            ->middleware('throttle:auth-login');
        Route::post('login-otp', [CustomerAuthController::class, 'loginWithOtp'])
            ->middleware('throttle:auth-login');
        Route::post('recover-pin', [CustomerAuthController::class, 'recoverPin'])
            ->middleware('throttle:otp');
    });

    // Authenticated customer routes
    Route::middleware(['auth:customer'])->group(function (): void {
        Route::get('me', [CustomerAuthController::class, 'me']);
        Route::patch('me', [CustomerAuthController::class, 'updateProfile']);
        Route::post('me/pin', [CustomerAuthController::class, 'updatePin']);
        Route::post('auth/logout', [CustomerAuthController::class, 'logout']);
        Route::get('kyc', [KycController::class, 'index']);
        Route::post('kyc', [KycController::class, 'store']);

        // Active customer accounts only (blocks pending, restricted, suspended, closed)
        Route::middleware(['customer.active'])->group(function (): void {
            Route::get('wallets', [LinkedWalletController::class, 'index']);
            Route::post('wallets', [LinkedWalletController::class, 'store']);
            Route::post('wallets/{wallet}/refresh', [LinkedWalletController::class, 'refresh'])
                ->middleware('throttle:wallet-refresh');
            Route::delete('wallets/{wallet}', [LinkedWalletController::class, 'destroy']);

            Route::get('payout-accounts/banks', [PayoutAccountController::class, 'banks']);
            Route::get('payout-accounts/resolve', [PayoutAccountController::class, 'resolve']);
            Route::get('payout-accounts', [PayoutAccountController::class, 'index']);
            Route::post('payout-accounts', [PayoutAccountController::class, 'store']);

            Route::get('p2p/my-ads', [AdvertisementController::class, 'mine']);
            Route::post('p2p/ads', [AdvertisementController::class, 'store']);
            Route::patch('p2p/ads/{ad}/status', [AdvertisementController::class, 'updateStatus']);

            Route::get('p2p/orders', [OrderController::class, 'index']);
            Route::post('p2p/orders', [OrderController::class, 'store'])
                ->middleware('throttle:financial-write');
            Route::get('p2p/orders/{order}', [OrderController::class, 'show']);
            Route::post('p2p/orders/{order}/deposit-hash', [OrderController::class, 'submitDepositHash'])
                ->middleware('throttle:wallet-refresh');
            Route::post('p2p/orders/{order}/cancel', [OrderController::class, 'cancel']);
            Route::post('p2p/orders/{order}/payment-sent', [OrderController::class, 'markPaymentSent']);
            Route::post('p2p/orders/{order}/confirm-release', [OrderController::class, 'confirmRelease']);
            Route::post('p2p/orders/{order}/disputes', [OrderController::class, 'openDispute']);
            Route::get('p2p/orders/{order}/messages', [OrderMessageController::class, 'index']);
            Route::post('p2p/orders/{order}/messages', [OrderMessageController::class, 'store']);

            // Instant Swaps (VERY <-> NGN, gated by editable swaps_enabled + KYC tier)
            Route::post('swaps/quotes', [SwapController::class, 'requestQuote'])
                ->middleware('throttle:financial-write');
            Route::post('swaps/quotes/{quote}/execute', [SwapController::class, 'executeQuote'])
                ->middleware('throttle:financial-write');
            Route::get('swaps/executions', [SwapController::class, 'executions']);

            // VERY Store (airtime, data, gift cards; gated by editable store_enabled + KYC tier)
            Route::post('store/orders', [StoreController::class, 'createOrder'])
                ->middleware('throttle:financial-write');
            Route::get('store/orders', [StoreController::class, 'orders']);
            Route::get('store/orders/{order}', [StoreController::class, 'showOrder']);
            Route::post('store/orders/{order}/pay-ngn/initialize', [StoreController::class, 'initializeNgnPayment'])
                ->middleware('throttle:financial-write');
            Route::post('store/orders/{order}/pay-ngn', [StoreController::class, 'payNgn'])
                ->middleware('throttle:financial-write');
            Route::post('store/orders/{order}/deposit-hash', [StoreController::class, 'submitVeryDepositHash'])
                ->middleware('throttle:wallet-refresh');

            // Earn Pools & Collateralized NGN Borrowing (gated off by default; strict custody segregation)
            Route::get('earn/positions', [EarnLendingController::class, 'positions']);
            Route::post('earn/positions', [EarnLendingController::class, 'supply'])
                ->middleware('throttle:financial-write');
            Route::post('earn/positions/{position}/deposit-hash', [EarnLendingController::class, 'confirmSupplyDepositHash'])
                ->middleware('throttle:wallet-refresh');
            Route::post('earn/positions/{position}/withdraw', [EarnLendingController::class, 'withdraw'])
                ->middleware('throttle:financial-write');

            Route::get('loans', [EarnLendingController::class, 'loans']);
            Route::get('loans/{loan}', [EarnLendingController::class, 'showLoan']);
            Route::post('loans/apply', [EarnLendingController::class, 'applyLoan'])
                ->middleware('throttle:financial-write');
            Route::post('loans/{loan}/collateral-hash', [EarnLendingController::class, 'submitCollateralDepositHash'])
                ->middleware('throttle:wallet-refresh');
            Route::post('loans/{loan}/repay/initialize', [EarnLendingController::class, 'initializeRepayment'])
                ->middleware('throttle:financial-write');
            Route::post('loans/{loan}/repay', [EarnLendingController::class, 'repayLoan'])
                ->middleware('throttle:financial-write');
        });
    });

    // Staff / Operations routes (isolated staff Sanctum guard + RBAC roles)
    Route::prefix('admin')->group(function (): void {
        Route::post('auth/login', [StaffAuthController::class, 'login'])
            ->middleware('throttle:auth-login');

        Route::middleware(['auth:staff', 'staff.role', 'throttle:admin-api'])->group(function (): void {
            Route::get('auth/me', [StaffAuthController::class, 'me']);
            Route::post('auth/logout', [StaffAuthController::class, 'logout']);
            Route::post('auth/mfa/setup', [StaffAuthController::class, 'setupMfa']);
            Route::post('auth/mfa/confirm', [StaffAuthController::class, 'confirmMfa']);

            Route::get('overview', [StaffOperationsController::class, 'overview']);
            Route::get('users', [StaffOperationsController::class, 'users'])
                ->middleware('staff.role:support_agent,compliance_officer,risk_officer,admin,super_admin');
            Route::get('kyc/cases', [StaffOperationsController::class, 'kycCases'])
                ->middleware('staff.role:compliance_officer,risk_officer,admin,super_admin');
            Route::get('risk/alerts', [StaffOperationsController::class, 'riskAlerts'])
                ->middleware('staff.role:compliance_officer,risk_officer,admin,super_admin');
            Route::post('risk/alerts/{alert}/resolve', [StaffOperationsController::class, 'resolveRiskAlert'])
                ->middleware('staff.role:compliance_officer,risk_officer,admin,super_admin');
            Route::get('audit-logs', [StaffOperationsController::class, 'auditLogs'])
                ->middleware('staff.role:compliance_officer,risk_officer,admin,super_admin');

            Route::patch('users/{user}/status', [StaffOperationsController::class, 'updateUserStatus'])
                ->middleware('staff.role:compliance_officer,risk_officer,admin,super_admin');

            Route::post('system/emergency-pause', [StaffOperationsController::class, 'setEmergencyPause'])
                ->middleware('staff.role:risk_officer,admin,super_admin');
            Route::get('settings', [StaffOperationsController::class, 'settings'])
                ->middleware('staff.role:finance_operator,risk_officer,compliance_officer,admin,super_admin');
            Route::patch('settings', [StaffOperationsController::class, 'updateSettings'])
                ->middleware('staff.role:admin,super_admin');

            Route::get('escrow/exceptions', [EscrowAdminController::class, 'exceptions'])
                ->middleware('staff.role:finance_operator,dispute_officer,compliance_officer,admin,super_admin');
            Route::get('escrow/releases', [EscrowAdminController::class, 'releases'])
                ->middleware('staff.role:finance_operator,dispute_officer,risk_officer,admin,super_admin');
            Route::get('escrow/refunds', [EscrowAdminController::class, 'refunds'])
                ->middleware('staff.role:finance_operator,dispute_officer,risk_officer,admin,super_admin');
            Route::get('disputes', [EscrowAdminController::class, 'disputes'])
                ->middleware('staff.role:dispute_officer,support_agent,compliance_officer,admin,super_admin');
            Route::post('escrow/reconcile', [EscrowAdminController::class, 'reconcile'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::post('escrow/releases/{release}/approve', [EscrowAdminController::class, 'approveRelease'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::post('escrow/releases/{release}/manual-settle', [EscrowAdminController::class, 'manualSettleRelease'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::post('escrow/deposits/{deposit}/refund', [EscrowAdminController::class, 'initiateRefund'])
                ->middleware('staff.role:dispute_officer,finance_operator,admin,super_admin');
            Route::post('escrow/refunds/{refund}/approve', [EscrowAdminController::class, 'approveRefund'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::post('escrow/refunds/{refund}/manual-settle', [EscrowAdminController::class, 'manualSettleRefund'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::post('escrow/exceptions/{deposit}/resolve', [EscrowAdminController::class, 'resolveException'])
                ->middleware('staff.role:finance_operator,dispute_officer,compliance_officer,admin,super_admin');
            Route::post('disputes/{dispute}/escalate', [EscrowAdminController::class, 'escalateDispute'])
                ->middleware('staff.role:dispute_officer,admin,super_admin');
            Route::post('kyc/{kycCase}/review', [StaffOperationsController::class, 'reviewKyc'])
                ->middleware('staff.role:compliance_officer,admin,super_admin');

            Route::get('swaps/config', [SwapAdminController::class, 'getConfig'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::patch('swaps/config', [SwapAdminController::class, 'updateConfig'])
                ->middleware('staff.role:admin,super_admin');
            Route::get('swaps/liquidity', [SwapAdminController::class, 'listLiquidity'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::post('swaps/liquidity/{source}/adjust', [SwapAdminController::class, 'adjustLiquidity'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::post('swaps/reconcile', [SwapAdminController::class, 'reconcile'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::get('market/trades', [SwapAdminController::class, 'marketTrades'])
                ->middleware('staff.role:risk_officer,compliance_officer,admin,super_admin');
            Route::post('market/trades/{trade}/invalidate', [SwapAdminController::class, 'invalidateMarketTrade'])
                ->middleware('staff.role:risk_officer,compliance_officer,admin,super_admin');

            Route::get('store/config', [StoreAdminController::class, 'getConfig'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::patch('store/config', [StoreAdminController::class, 'updateConfig'])
                ->middleware('staff.role:admin,super_admin');
            Route::get('store/products', [StoreAdminController::class, 'products'])
                ->middleware('staff.role:support_agent,finance_operator,risk_officer,admin,super_admin');
            Route::post('store/products', [StoreAdminController::class, 'upsertProduct'])
                ->middleware('staff.role:admin,super_admin');
            Route::post('store/float/adjust', [StoreAdminController::class, 'adjustFloat'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::get('store/orders', [StoreAdminController::class, 'orders'])
                ->middleware('staff.role:support_agent,finance_operator,dispute_officer,admin,super_admin');
            Route::post('store/orders/{order}/requery', [StoreAdminController::class, 'requeryOrder'])
                ->middleware('staff.role:support_agent,finance_operator,admin,super_admin');
            Route::post('store/orders/{order}/refund', [StoreAdminController::class, 'refundOrder'])
                ->middleware('staff.role:finance_operator,dispute_officer,admin,super_admin');
            Route::post('store/reconcile', [StoreAdminController::class, 'reconcile'])
                ->middleware('staff.role:finance_operator,admin,super_admin');

            Route::get('lending/config', [LendingAdminController::class, 'getConfig'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::patch('lending/config', [LendingAdminController::class, 'updateConfig'])
                ->middleware('staff.role:admin,super_admin');
            Route::post('lending/capital/adjust', [LendingAdminController::class, 'adjustCapital'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::get('lending/liquidations', [LendingAdminController::class, 'liquidations'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::post('lending/liquidations/{liquidation}/approve', [LendingAdminController::class, 'approveLiquidation'])
                ->middleware('staff.role:risk_officer,finance_operator,admin,super_admin');
            Route::post('lending/evaluate-health', [LendingAdminController::class, 'evaluateHealth'])
                ->middleware('staff.role:risk_officer,admin,super_admin');
            Route::post('lending/reconcile', [LendingAdminController::class, 'reconcile'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::post('lending/reconcile-onchain', [LendingAdminController::class, 'reconcileOnchain'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::get('lending/pools', [LendingAdminController::class, 'pools'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::patch('lending/pools/{pool}', [LendingAdminController::class, 'updatePool'])
                ->middleware('staff.role:admin,super_admin');
            Route::post('lending/earn/reserve/adjust', [LendingAdminController::class, 'adjustEarnReserve'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::post('lending/earn/accrue', [LendingAdminController::class, 'accrueEarnYield'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::get('lending/earn-withdrawals', [LendingAdminController::class, 'earnWithdrawals'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::post('lending/earn-withdrawals/{position}/manual-settle', [LendingAdminController::class, 'manualSettleEarnWithdrawal'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::get('lending/disbursements', [LendingAdminController::class, 'disbursements'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::post('lending/loans/{loan}/confirm-disbursement', [LendingAdminController::class, 'confirmDisbursement'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
            Route::get('lending/collateral-releases', [LendingAdminController::class, 'collateralReleases'])
                ->middleware('staff.role:finance_operator,risk_officer,admin,super_admin');
            Route::post('lending/collateral/{position}/manual-settle', [LendingAdminController::class, 'manualSettleCollateralRelease'])
                ->middleware('staff.role:finance_operator,admin,super_admin');
        });
    });
});
