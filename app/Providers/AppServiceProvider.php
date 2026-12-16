<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\BlockchainGateway\Contracts\ExplorerClientInterface;
use App\Domains\BlockchainGateway\Services\VeryChainRpcClient;
use App\Domains\BlockchainGateway\Services\VeryScanClient;
use App\Domains\Escrow\Contracts\EscrowSignerInterface;
use App\Domains\Escrow\Services\DisabledDevEscrowSigner;
use App\Domains\IdentityAccess\Contracts\SmsTransportInterface;
use App\Domains\IdentityAccess\Services\TermiiSmsTransport;
use App\Domains\PaymentVerification\Contracts\BankAccountResolverInterface;
use App\Domains\PaymentVerification\Contracts\PaymentGatewayInterface;
use App\Domains\PaymentVerification\Services\BankAccountResolver;
use App\Domains\PaymentVerification\Services\PaystackPaymentGateway;
use App\Domains\Store\Contracts\StoreProviderInterface;
use App\Domains\Store\Services\NigerianVasHttpProvider;
use App\Domains\Swaps\Contracts\LiquidityProviderInterface;
use App\Domains\Swaps\Services\PlatformInventoryProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BlockchainGatewayInterface::class, VeryChainRpcClient::class);
        $this->app->bind(ExplorerClientInterface::class, VeryScanClient::class);
        $this->app->bind(EscrowSignerInterface::class, DisabledDevEscrowSigner::class);
        $this->app->bind(SmsTransportInterface::class, TermiiSmsTransport::class);
        $this->app->bind(BankAccountResolverInterface::class, BankAccountResolver::class);
        $this->app->bind(PaymentGatewayInterface::class, PaystackPaymentGateway::class);
        $this->app->bind(LiquidityProviderInterface::class, PlatformInventoryProvider::class);
        $this->app->bind(StoreProviderInterface::class, NigerianVasHttpProvider::class);
    }

    public function boot(): void
    {
        RateLimiter::for('otp', static function (Request $request): Limit {
            return Limit::perMinute(5)->by($request->ip().'|'.$request->input('phone', ''));
        });

        RateLimiter::for('auth-login', static function (Request $request): Limit {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('wallet-refresh', static function (Request $request): Limit {
            return Limit::perMinute(12)->by((string) ($request->user('customer')?->id ?? $request->ip()));
        });

        RateLimiter::for('financial-write', static function (Request $request): Limit {
            return Limit::perMinute(30)->by((string) ($request->user('customer')?->id ?? $request->ip()));
        });

        RateLimiter::for('webhook-inbound', static function (Request $request): Limit {
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('admin-api', static function (Request $request): Limit {
            return Limit::perMinute(120)->by((string) ($request->user('staff')?->id ?? $request->ip()));
        });
    }
}
