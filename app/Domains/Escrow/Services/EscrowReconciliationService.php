<?php

declare(strict_types=1);

namespace App\Domains\Escrow\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\BlockchainGateway\Contracts\BlockchainGatewayInterface;
use App\Domains\Escrow\Models\EscrowWalletConfiguration;
use App\Domains\Ledger\Models\LedgerAccount;
use App\Domains\Ledger\ValueObjects\WeiAmount;
use App\Domains\RiskCompliance\Models\RiskAlert;

class EscrowReconciliationService
{
    public function __construct(
        private readonly BlockchainGatewayInterface $gateway,
    ) {
    }

    /**
     * Compare shared escrow on-chain VERY balance against ledger asset & obligations.
     *
     * @return array{
     *     escrow_address: string,
     *     onchain_wei: string,
     *     ledger_asset_wei: string,
     *     obligations_wei: string,
     *     is_balanced: bool,
     *     variance_wei: string
     * }
     */
    public function reconcile(): array
    {
        $config = EscrowWalletConfiguration::query()->where('is_active', true)->first();
        $escrowAddress = PlatformSettingsCatalog::activeEscrowAddress() ?: ($config?->address ?? strtolower((string) config('venance.escrow.shared_address')));

        $onchain = $this->gateway->getNativeBalance($escrowAddress)->balance;

        $assetBalance = $this->accountWei('escrow_asset_onchain')
            ->add($this->accountWei('store_escrow_asset_very'));
        $openOrders = $this->accountWei('escrow_liability_open_orders');
        $pendingReleases = $this->accountWei('escrow_pending_release_liability');
        $pendingRefunds = $this->accountWei('escrow_pending_refund_liability');
        $storeLiabilities = $this->accountWei('store_very_escrow_liability')
            ->add($this->accountWei('store_refund_payable_very'));

        $obligations = $openOrders->add($pendingReleases)->add($pendingRefunds)->add($storeLiabilities);

        // Strict zero-variance check: both deficits (< 0) and unallocated surpluses (> 0) must alert.
        $variance = bcsub($onchain->toWei(), $assetBalance->toWei(), 0);
        $isBalanced = bccomp($variance, '0', 0) === 0 && $onchain->gte($obligations);

        if (! $isBalanced) {
            RiskAlert::query()->create([
                'alert_type' => 'escrow_reconciliation_mismatch',
                'severity' => 'critical',
                'status' => 'open',
                'details' => [
                    'escrow_address' => $escrowAddress,
                    'onchain_wei' => $onchain->toWei(),
                    'ledger_asset_wei' => $assetBalance->toWei(),
                    'obligations_wei' => $obligations->toWei(),
                    'variance_wei' => $variance,
                ],
            ]);
        }

        return [
            'escrow_address' => $escrowAddress,
            'onchain_wei' => $onchain->toWei(),
            'ledger_asset_wei' => $assetBalance->toWei(),
            'obligations_wei' => $obligations->toWei(),
            'is_balanced' => $isBalanced,
            'variance_wei' => $variance,
        ];
    }

    private function accountWei(string $code): WeiAmount
    {
        $raw = (string) (LedgerAccount::query()->where('code', $code)->value('balance_base_units') ?? '0');
        if (str_contains($raw, '.')) {
            $raw = explode('.', $raw, 2)[0];
        }

        return WeiAmount::fromWei($raw === '' ? '0' : $raw);
    }
}
