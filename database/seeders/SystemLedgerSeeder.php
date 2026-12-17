<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Ledger\Enums\AssetCode;
use App\Domains\Ledger\Enums\EntryDirection;
use App\Domains\Ledger\Models\LedgerAccount;
use Illuminate\Database\Seeder;

class SystemLedgerSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            [
                'code' => 'escrow_asset_onchain',
                'name' => 'Shared Escrow On-Chain VERY Asset',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'escrow_liability_open_orders',
                'name' => 'Open P2P Order Escrow Liability',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'escrow_pending_release_liability',
                'name' => 'Pending Escrow Release Liability',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'escrow_pending_refund_liability',
                'name' => 'Pending Escrow Refund Liability',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'platform_fee_revenue',
                'name' => 'Platform Fee Revenue (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'platform_gas_float',
                'name' => 'Platform Gas Float (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'swap_inventory_very',
                'name' => 'Platform Swap Inventory (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'swap_inventory_ngn',
                'name' => 'Platform Swap Inventory (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'swap_settlement_payable_very',
                'name' => 'Swap Settlement Payable (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'swap_settlement_payable_ngn',
                'name' => 'Swap Settlement Payable (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'swap_fee_revenue_very',
                'name' => 'Swap Fee Revenue (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'swap_fee_revenue_ngn',
                'name' => 'Swap Fee Revenue (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'swap_position_clearing_very',
                'name' => 'Platform Swap FX Position & Capital Clearing (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'swap_position_clearing_ngn',
                'name' => 'Platform Swap FX Position & Capital Clearing (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'store_provider_float_ngn',
                'name' => 'VERY Store VAS Provider Float (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'store_float_capital_ngn',
                'name' => 'VERY Store VAS Float Capital (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'store_sales_collections_ngn',
                'name' => 'VERY Store Customer NGN Collections (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'store_customer_payable_ngn',
                'name' => 'VERY Store Pending Customer NGN Orders (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'store_fee_revenue_ngn',
                'name' => 'VERY Store Fee Revenue (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'store_refund_payable_ngn',
                'name' => 'VERY Store Customer Refund Liability (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'store_escrow_asset_very',
                'name' => 'VERY Store Shared Escrow Asset (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'store_very_escrow_liability',
                'name' => 'VERY Store Pending VERY Order Liability (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'store_very_settlement_clearing',
                'name' => 'VERY Store VERY Settlement Clearing (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'store_very_ngn_cost_clearing',
                'name' => 'VERY Store Cross-Currency Cost Clearing (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'store_fee_revenue_very',
                'name' => 'VERY Store Fee Revenue (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'store_refund_payable_very',
                'name' => 'VERY Store Customer Refund Liability (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'earn_pool_asset_very',
                'name' => 'Segregated Earn Pool On-Chain Asset (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'earn_user_principal_liability',
                'name' => 'Earn Pool User Supplied Principal Liability (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'earn_yield_expense_very',
                'name' => 'Earn Pool Variable Yield Expense (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'earn_user_yield_payable',
                'name' => 'Earn Pool User Accrued Yield Payable (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'earn_fee_revenue_very',
                'name' => 'Earn Pool Platform Fee Revenue (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'earn_yield_reserve_very',
                'name' => 'Earn Treasury Yield Reserve Budget (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'collateral_vault_asset_very',
                'name' => 'Segregated Loan Collateral Vault Asset (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'collateral_user_liability_very',
                'name' => 'Locked Borrower Collateral Liability (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'lending_capital_ngn',
                'name' => 'Platform NGN Lending Capital Pool (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'lending_funding_equity_ngn',
                'name' => 'Platform Lending Capital Equity (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'loans_receivable_ngn',
                'name' => 'Active Borrower Principal Receivable (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'loans_interest_revenue_ngn',
                'name' => 'Lending Interest Revenue (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'loans_fee_revenue_ngn',
                'name' => 'Lending Origination and Liquidation Fee Revenue (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Credit,
            ],
            [
                'code' => 'liquidation_clearing_ngn',
                'name' => 'Collateral Liquidation NGN Settlement Clearing (NGN)',
                'asset_code' => AssetCode::NGN,
                'normal_balance' => EntryDirection::Debit,
            ],
            [
                'code' => 'liquidation_very_clearing',
                'name' => 'Collateral Liquidation VERY Settlement Clearing (VERY)',
                'asset_code' => AssetCode::VERY,
                'normal_balance' => EntryDirection::Credit,
            ],
        ];

        foreach ($accounts as $account) {
            LedgerAccount::query()->firstOrCreate(
                ['code' => $account['code']],
                [
                    'name' => $account['name'],
                    'asset_code' => $account['asset_code'],
                    'normal_balance' => $account['normal_balance'],
                    'balance_base_units' => '0',
                    'is_system' => true,
                ],
            );
        }
    }
}
