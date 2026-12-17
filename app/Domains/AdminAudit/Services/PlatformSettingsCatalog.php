<?php

declare(strict_types=1);

namespace App\Domains\AdminAudit\Services;

use App\Domains\AdminAudit\Models\SystemSetting;
use App\Domains\Escrow\Models\EscrowWalletConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Central catalog & DB-first resolver for all runtime platform, custody, chain, and provider settings.
 * Secret keys are encrypted at rest via SystemSetting and never exposed in plaintext via API or audit logs.
 */
class PlatformSettingsCatalog
{
    public const array PLACEHOLDER_ADDRESSES = [
        '0x000000000000000000000000000000000000e5c0',
        '0x000000000000000000000000000000000000ea01',
        '0x000000000000000000000000000000000000c011',
        '0x0000000000000000000000000000000000000000',
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            // --- Custody & Escrow ---
            [
                'key' => 'escrow_shared_address',
                'category' => 'custody',
                'label' => 'P2P Shared Escrow Address',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => strtolower((string) config('venance.escrow.shared_address')),
                'description' => 'Platform-controlled VeryChain shared escrow deposit wallet (0x...). Must stay strictly segregated from Earn & Loan custody.',
            ],
            [
                'key' => 'escrow_max_liability_wei',
                'category' => 'custody',
                'label' => 'Max Open Escrow Liability (wei)',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.escrow.max_liability_wei', '100000000000000000000000'),
                'description' => 'Maximum open aggregate escrow obligation allowed across active orders.',
            ],
            [
                'key' => 'escrow_high_value_threshold_wei',
                'category' => 'custody',
                'label' => 'Dual-Approval Threshold (wei)',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.escrow.high_value_threshold_wei', '5000000000000000000000'),
                'description' => 'Orders at or above this wei value require second-officer dual approval before release or refund.',
            ],
            [
                'key' => 'escrow_signer_mode',
                'category' => 'custody',
                'label' => 'Escrow Payout Mode',
                'value_type' => 'string',
                'is_secret' => false,
                'options' => ['manual', 'remote'],
                'default' => static fn (): string => strtolower((string) config('venance.escrow.signer_mode', 'manual')),
                'description' => 'manual = operator signs externally and records verified tx_hash in Admin; remote = delegates to EscrowSignerInterface.',
            ],
            [
                'key' => 'earn_pool_address',
                'category' => 'custody',
                'label' => 'Earn Pool Custody Address',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => strtolower((string) config('venance.lending.earn_pool_address')),
                'description' => 'Segregated VeryChain custody address for VERY Earn pools (must differ from P2P escrow and loan collateral vault).',
            ],
            [
                'key' => 'collateral_vault_address',
                'category' => 'custody',
                'label' => 'Collateral Vault Address',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => strtolower((string) config('venance.lending.collateral_vault_address')),
                'description' => 'Segregated VeryChain custody address for loan collateral deposits (must differ from P2P escrow and earn pool).',
            ],
            [
                'key' => 'p2p_fee_bps',
                'category' => 'custody',
                'label' => 'P2P Fee (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.p2p.fee_bps', 50),
                'description' => 'Platform fee deducted from released P2P VERY escrow in basis points.',
            ],
            [
                'key' => 'p2p_min_order_wei',
                'category' => 'custody',
                'label' => 'P2P Min Order (wei)',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.p2p.min_order_wei', '1000000000000000000'),
                'description' => 'Platform floor for P2P advertisement min_order_wei.',
            ],
            [
                'key' => 'p2p_deposit_deadline_minutes',
                'category' => 'custody',
                'label' => 'Deposit Deadline (min)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.p2p.deposit_deadline_minutes', 30),
                'description' => 'Minutes given to seller to fund VERY escrow before order auto-expires.',
            ],
            [
                'key' => 'p2p_payment_deadline_minutes',
                'category' => 'custody',
                'label' => 'Fiat Payment Deadline (min)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.p2p.payment_deadline_minutes', 30),
                'description' => 'Minutes given to buyer to transfer NGN after escrow finality.',
            ],
            [
                'key' => 'p2p_refund_gas_deduction_wei',
                'category' => 'custody',
                'label' => 'Refund Gas Deduction (wei)',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.p2p.refund_gas_deduction_wei', '21000000000000'),
                'description' => 'Optional network gas deduction applied to exception refunds when deduct_gas=true.',
            ],

            // --- P2P & Global Price Oracle ---
            [
                'key' => 'very_reference_usd_micros',
                'category' => 'p2p',
                'label' => 'Global VERY Ref Price (micro-USD)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.oracle.very_reference_usd_micros', 3500),
                'description' => 'Global USD anchor per VERY in micro-USD (3500 = $0.0035) used when VeryScan coin_price is unavailable.',
            ],
            [
                'key' => 'veryscan_price_sync_enabled',
                'category' => 'p2p',
                'label' => 'Auto-Sync VeryScan Price',
                'value_type' => 'boolean',
                'is_secret' => false,
                'default' => static fn (): string => config('venance.oracle.veryscan_price_sync_enabled', true) ? 'true' : 'false',
                'description' => 'Poll VeryScan /api/v2/stats coin_price automatically so VERY/USD switches live post-TGE.',
            ],
            [
                'key' => 'p2p_price_band_mode',
                'category' => 'p2p',
                'label' => 'P2P Price Regulation Mode',
                'value_type' => 'string',
                'is_secret' => false,
                'options' => ['collar', 'fixed_peg', 'off'],
                'default' => static fn (): string => (string) config('venance.oracle.p2p_price_band_mode', 'collar'),
                'description' => 'collar = restrict P2P ads within +-collar_bps of global ref; fixed_peg = exact global ref only; off = unrestricted.',
            ],
            [
                'key' => 'p2p_price_collar_bps',
                'category' => 'p2p',
                'label' => 'P2P Price Collar Width (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.oracle.p2p_price_collar_bps', 3500),
                'description' => 'Permitted deviation band above and below global reference in basis points (3500 = +-35%).',
            ],
            [
                'key' => 'oracle_manual_usd_ngn_kobo',
                'category' => 'p2p',
                'label' => 'Manual USD/NGN Override (kobo)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.oracle.manual_usd_ngn_kobo', 0),
                'description' => 'Optional fixed USD/NGN exchange rate in kobo (0 = use live open.er-api.com USD/NGN feed).',
            ],
            [
                'key' => 'oracle_last_usd_ngn_kobo',
                'category' => 'p2p',
                'label' => 'Cached FX USD/NGN (kobo)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.oracle.last_usd_ngn_kobo', 136925),
                'description' => 'Last synced USD/NGN rate in kobo from open.er-api.com (used as offline/rate-limit fallback).',
            ],

            // --- VeryChain & RPC ---
            [
                'key' => 'verychain_network_name',
                'category' => 'verychain',
                'label' => 'Network Display Name',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('verychain.network_name', 'Verychain'),
                'description' => 'Human-readable network label returned in wallet responses.',
            ],
            [
                'key' => 'verychain_chain_id',
                'category' => 'verychain',
                'label' => 'Chain ID',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('verychain.chain_id', 4613),
                'description' => 'Authoritative EVM chain ID asserted before every RPC verification (default 4613).',
            ],
            [
                'key' => 'verychain_rpc_url',
                'category' => 'verychain',
                'label' => 'Primary JSON-RPC URL',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('verychain.rpc_url', 'https://rpc.verylabs.io'),
                'description' => 'Primary VeryChain JSON-RPC endpoint for authoritative deposit & balance verification.',
            ],
            [
                'key' => 'verychain_fallback_rpc_url',
                'category' => 'verychain',
                'label' => 'Fallback JSON-RPC URL',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) (config('verychain.fallback_rpc_url') ?? ''),
                'description' => 'Optional secondary VeryChain JSON-RPC URL used if primary fails.',
            ],
            [
                'key' => 'verychain_rpc_timeout_seconds',
                'category' => 'verychain',
                'label' => 'RPC Timeout (sec)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('verychain.rpc_timeout_seconds', 8),
                'description' => 'HTTP request timeout in seconds for JSON-RPC calls.',
            ],
            [
                'key' => 'verychain_confirmations_required',
                'category' => 'verychain',
                'label' => 'Finality Confirmations',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('verychain.confirmations_required', 12),
                'description' => 'Minimum VeryChain confirmations before crediting escrow deposits.',
            ],
            [
                'key' => 'verychain_veryscan_base_url',
                'category' => 'verychain',
                'label' => 'VeryScan Explorer Base URL',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('verychain.veryscan_base_url', 'https://www.veryscan.io'),
                'description' => 'Secondary Blockscout explorer base URL used for discovery and monitoring.',
            ],
            [
                'key' => 'verychain_veryscan_timeout_seconds',
                'category' => 'verychain',
                'label' => 'VeryScan Timeout (sec)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('verychain.veryscan_timeout_seconds', 8),
                'description' => 'HTTP timeout in seconds for VeryScan explorer API queries.',
            ],

            // --- Auth, OTP, Termii & Wallets ---
            [
                'key' => 'otp_enabled',
                'category' => 'auth',
                'label' => 'Enable SMS OTP Verification',
                'value_type' => 'boolean',
                'is_secret' => false,
                'default' => static fn (): string => config('venance.auth.otp_enabled') ? 'true' : 'false',
                'description' => 'Require SMS OTP verification for registration, OTP login, and PIN recovery.',
            ],
            [
                'key' => 'otp_driver',
                'category' => 'auth',
                'label' => 'SMS OTP Driver',
                'value_type' => 'string',
                'is_secret' => false,
                'options' => ['log', 'termii'],
                'default' => static fn (): string => strtolower((string) config('venance.auth.otp_driver', 'log')),
                'description' => 'SMS delivery adapter (log for local dev, termii for production Nigeria DND SMS).',
            ],
            [
                'key' => 'otp_ttl_minutes',
                'category' => 'auth',
                'label' => 'OTP Expiry (min)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.auth.otp_ttl_minutes', 10),
                'description' => 'Lifetime in minutes of issued OTP codes.',
            ],
            [
                'key' => 'pin_max_attempts',
                'category' => 'auth',
                'label' => 'PIN Lockout Threshold',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.auth.pin_max_attempts', 5),
                'description' => 'Failed PIN attempts before temporary lockout and risk alert.',
            ],
            [
                'key' => 'pin_lockout_minutes',
                'category' => 'auth',
                'label' => 'PIN Lockout Window (min)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.auth.pin_lockout_minutes', 15),
                'description' => 'Duration of customer login lockout after repeated bad PINs.',
            ],
            [
                'key' => 'termii_base_url',
                'category' => 'auth',
                'label' => 'Termii API Base URL',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.auth.termii.base_url', 'https://api.ng.termii.com'),
                'description' => 'Termii messaging API root URL.',
            ],
            [
                'key' => 'termii_sender_id',
                'category' => 'auth',
                'label' => 'Termii Sender ID',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.auth.termii.sender_id', 'Venance'),
                'description' => 'Approved Termii alphanumeric sender ID.',
            ],
            [
                'key' => 'termii_channel',
                'category' => 'auth',
                'label' => 'Termii Channel',
                'value_type' => 'string',
                'is_secret' => false,
                'options' => ['dnd', 'generic', 'whatsapp'],
                'default' => static fn (): string => (string) config('venance.auth.termii.channel', 'dnd'),
                'description' => 'Termii SMS routing channel (dnd recommended for Nigerian OTP delivery).',
            ],
            [
                'key' => 'termii_api_key',
                'category' => 'auth',
                'label' => 'Termii API Key (Secret)',
                'value_type' => 'string',
                'is_secret' => true,
                'default' => static fn (): string => (string) config('venance.auth.termii.api_key', ''),
                'description' => 'Termii API secret credential (stored encrypted; never returned in plaintext).',
            ],
            [
                'key' => 'wallet_max_active_per_user',
                'category' => 'auth',
                'label' => 'Max Linked Wallets per User',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.wallet.max_active_per_user', 1),
                'description' => 'Maximum simultaneous active read-only wallet addresses per customer.',
            ],
            [
                'key' => 'wallet_change_cooldown_hours',
                'category' => 'auth',
                'label' => 'Wallet Change Cooldown (hrs)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.wallet.change_cooldown_hours', 4),
                'description' => 'Cooling-off window in hours after wallet disconnect/change or PIN recovery.',
            ],
            [
                'key' => 'wallet_poll_interval_seconds',
                'category' => 'auth',
                'label' => 'Wallet Balance Poll Interval (sec)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.wallet.poll_interval_seconds', 30),
                'description' => 'Interval communicated to customer frontend for balance polling.',
            ],
            [
                'key' => 'wallet_balance_cache_ttl_seconds',
                'category' => 'auth',
                'label' => 'Balance Snapshot Cache TTL (sec)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.wallet.balance_cache_ttl_seconds', 15),
                'description' => 'Freshness TTL before passive /wallets reads call VeryChain RPC.',
            ],
            [
                'key' => 'active_tos_version',
                'category' => 'auth',
                'label' => 'Active Terms Version',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => '2026.12.1',
                'description' => 'Required Terms of Service version for customer onboarding.',
            ],
            [
                'key' => 'active_privacy_version',
                'category' => 'auth',
                'label' => 'Active Privacy Version',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => '2026.12.1',
                'description' => 'Required Privacy Notice version for customer onboarding.',
            ],
            [
                'key' => 'active_risk_disclosure_version',
                'category' => 'auth',
                'label' => 'Active Risk Disclosure Version',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => '2026.12.1',
                'description' => 'Required Risk Disclosure version for customer onboarding.',
            ],

            // --- Payments & Paystack ---
            [
                'key' => 'payment_bank_resolver_driver',
                'category' => 'payments',
                'label' => 'Bank Account Resolver Driver',
                'value_type' => 'string',
                'is_secret' => false,
                'options' => ['local', 'paystack'],
                'default' => static fn (): string => strtolower((string) config('venance.payment.bank_resolver_driver', 'local')),
                'description' => 'Resolver used to verify Nigerian NUBAN account names (paystack required in prod).',
            ],
            [
                'key' => 'payment_gateway_driver',
                'category' => 'payments',
                'label' => 'NGN Payment Gateway Driver',
                'value_type' => 'string',
                'is_secret' => false,
                'options' => ['sandbox', 'paystack'],
                'default' => static fn (): string => strtolower((string) config('venance.payment.gateway_driver', 'sandbox')),
                'description' => 'Payment gateway used for Store checkout, Swaps NGN payouts, and Loan repayments.',
            ],
            [
                'key' => 'paystack_base_url',
                'category' => 'payments',
                'label' => 'Paystack API Base URL',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.payment.paystack_base_url', 'https://api.paystack.co'),
                'description' => 'Paystack REST API base URL.',
            ],
            [
                'key' => 'paystack_public_key',
                'category' => 'payments',
                'label' => 'Paystack Public Key',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.payment.paystack_public_key', ''),
                'description' => 'Paystack public key.',
            ],
            [
                'key' => 'paystack_secret_key',
                'category' => 'payments',
                'label' => 'Paystack Secret Key (Secret)',
                'value_type' => 'string',
                'is_secret' => true,
                'default' => static fn (): string => (string) config('venance.payment.paystack_secret_key', ''),
                'description' => 'Paystack secret API key & webhook HMAC verifier (encrypted at rest).',
            ],

            // --- Store & VAS ---
            [
                'key' => 'store_enabled',
                'category' => 'store',
                'label' => 'Enable VERY Store',
                'value_type' => 'boolean',
                'is_secret' => false,
                'default' => static fn (): string => config('venance.store.enabled') ? 'true' : 'false',
                'description' => 'Master gate for VERY Store customer checkout.',
            ],
            [
                'key' => 'store_provider_driver',
                'category' => 'store',
                'label' => 'VAS Fulfillment Driver',
                'value_type' => 'string',
                'is_secret' => false,
                'options' => ['sandbox', 'vtpass', 'reloadly', 'hybrid'],
                'default' => static fn (): string => strtolower((string) config('venance.store.provider_driver', 'sandbox')),
                'description' => 'Aggregator driver used by NigerianVasHttpProvider.',
            ],
            [
                'key' => 'store_fee_bps',
                'category' => 'store',
                'label' => 'Store Fee (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.store.fee_bps', 150),
                'description' => 'Store service fee in basis points.',
            ],
            [
                'key' => 'store_min_kyc_tier',
                'category' => 'store',
                'label' => 'Store Min KYC Tier',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.store.min_kyc_tier', 1),
                'description' => 'Minimum KYC tier required to place store orders.',
            ],
            [
                'key' => 'store_payment_ttl_minutes',
                'category' => 'store',
                'label' => 'Store Payment TTL (min)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.store.payment_ttl_minutes', 15),
                'description' => 'Payment expiry window in minutes for VERY Store orders.',
            ],
            [
                'key' => 'store_max_order_kobo',
                'category' => 'store',
                'label' => 'Store Max Order (kobo)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.store.max_order_kobo', 10000000),
                'description' => 'Maximum single VERY Store order value in kobo.',
            ],
            [
                'key' => 'store_timeout_seconds',
                'category' => 'store',
                'label' => 'VAS HTTP Timeout (sec)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.store.timeout_seconds', 15),
                'description' => 'Timeout for outbound VTPass / Reloadly requests.',
            ],
            [
                'key' => 'store_vtpass_base_url',
                'category' => 'store',
                'label' => 'VTPass Base URL',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.store.vtpass.base_url', 'https://sandbox.vtpass.com/api'),
                'description' => 'VTPass API root URL.',
            ],
            [
                'key' => 'store_vtpass_api_key',
                'category' => 'store',
                'label' => 'VTPass API Key (Secret)',
                'value_type' => 'string',
                'is_secret' => true,
                'default' => static fn (): string => (string) config('venance.store.vtpass.api_key', ''),
                'description' => 'VTPass API key (encrypted at rest).',
            ],
            [
                'key' => 'store_vtpass_secret_key',
                'category' => 'store',
                'label' => 'VTPass Secret Key (Secret)',
                'value_type' => 'string',
                'is_secret' => true,
                'default' => static fn (): string => (string) config('venance.store.vtpass.secret_key', ''),
                'description' => 'VTPass secret key (encrypted at rest).',
            ],
            [
                'key' => 'store_reloadly_base_url',
                'category' => 'store',
                'label' => 'Reloadly Base URL',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.store.reloadly.base_url', 'https://topups-sandbox.reloadly.com'),
                'description' => 'Reloadly API root URL.',
            ],
            [
                'key' => 'store_reloadly_client_id',
                'category' => 'store',
                'label' => 'Reloadly Client ID (Secret)',
                'value_type' => 'string',
                'is_secret' => true,
                'default' => static fn (): string => (string) config('venance.store.reloadly.client_id', ''),
                'description' => 'Reloadly OAuth client ID (encrypted at rest).',
            ],
            [
                'key' => 'store_reloadly_client_secret',
                'category' => 'store',
                'label' => 'Reloadly Client Secret (Secret)',
                'value_type' => 'string',
                'is_secret' => true,
                'default' => static fn (): string => (string) config('venance.store.reloadly.client_secret', ''),
                'description' => 'Reloadly OAuth client secret (encrypted at rest).',
            ],
            [
                'key' => 'store_webhook_secret',
                'category' => 'store',
                'label' => 'Store Webhook HMAC Secret (Secret)',
                'value_type' => 'string',
                'is_secret' => true,
                'default' => static fn (): string => (string) config('venance.store.webhook_secret', ''),
                'description' => 'HMAC-SHA256 secret verifying inbound /webhooks/store/{provider} requests.',
            ],

            // --- Swaps & Market ---
            [
                'key' => 'swaps_enabled',
                'category' => 'swaps',
                'label' => 'Enable Instant Swaps',
                'value_type' => 'boolean',
                'is_secret' => false,
                'default' => static fn (): string => config('venance.swaps.enabled') ? 'true' : 'false',
                'description' => 'Master gate for instant VERY <-> NGN swaps.',
            ],
            [
                'key' => 'swaps_quote_ttl_seconds',
                'category' => 'swaps',
                'label' => 'Swap Quote TTL (sec)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.swaps.quote_ttl_seconds', 30),
                'description' => 'Executable swap quote expiry window in seconds.',
            ],
            [
                'key' => 'swaps_fee_bps',
                'category' => 'swaps',
                'label' => 'Swap Fee (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.swaps.fee_bps', 50),
                'description' => 'Instant swap fee in basis points.',
            ],
            [
                'key' => 'swaps_min_kyc_tier',
                'category' => 'swaps',
                'label' => 'Swaps Min KYC Tier',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.swaps.min_kyc_tier', 1),
                'description' => 'Minimum KYC tier required to request or execute swaps.',
            ],
            [
                'key' => 'swaps_min_very_wei',
                'category' => 'swaps',
                'label' => 'Swap Min Size (wei)',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.swaps.min_very_wei', '1000000000000000000'),
                'description' => 'Minimum swap size in VERY wei.',
            ],
            [
                'key' => 'swaps_max_very_wei',
                'category' => 'swaps',
                'label' => 'Swap Max Size (wei)',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.swaps.max_very_wei', '5000000000000000000000'),
                'description' => 'Maximum swap size in VERY wei.',
            ],
            [
                'key' => 'swaps_max_deviation_bps',
                'category' => 'swaps',
                'label' => 'Max Market Deviation (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.swaps.max_deviation_bps', 500),
                'description' => 'Maximum allowed quote & market outlier deviation in basis points.',
            ],

            // --- Earn & Lending ---
            [
                'key' => 'earn_enabled',
                'category' => 'lending',
                'label' => 'Enable Earn Pools',
                'value_type' => 'boolean',
                'is_secret' => false,
                'default' => static fn (): string => config('venance.lending.earn_enabled') ? 'true' : 'false',
                'description' => 'Master gate for VERY Earn pools (keep false until legal & custody sign-off).',
            ],
            [
                'key' => 'loans_enabled',
                'category' => 'lending',
                'label' => 'Enable Collateral Loans',
                'value_type' => 'boolean',
                'is_secret' => false,
                'default' => static fn (): string => config('venance.lending.loans_enabled') ? 'true' : 'false',
                'description' => 'Master gate for over-collateralized NGN borrowing.',
            ],
            [
                'key' => 'lending_min_kyc_tier',
                'category' => 'lending',
                'label' => 'Lending Min KYC Tier',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.min_kyc_tier', 1),
                'description' => 'Minimum KYC tier required for Earn & Borrowing.',
            ],
            [
                'key' => 'loans_initial_ltv_bps',
                'category' => 'lending',
                'label' => 'Initial Max LTV (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.initial_ltv_bps', 5000),
                'description' => 'Maximum initial Loan-to-Value in basis points.',
            ],
            [
                'key' => 'loans_margin_call_ltv_bps',
                'category' => 'lending',
                'label' => 'Margin Call LTV (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.margin_call_ltv_bps', 6500),
                'description' => 'Margin call warning LTV threshold in basis points.',
            ],
            [
                'key' => 'loans_liquidation_ltv_bps',
                'category' => 'lending',
                'label' => 'Liquidation LTV (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.liquidation_ltv_bps', 7500),
                'description' => 'Liquidation LTV threshold in basis points.',
            ],
            [
                'key' => 'loans_base_apr_bps',
                'category' => 'lending',
                'label' => 'Loan Base APR (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.base_apr_bps', 1800),
                'description' => 'Annualized loan interest rate in basis points.',
            ],
            [
                'key' => 'loans_origination_fee_bps',
                'category' => 'lending',
                'label' => 'Origination Fee (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.origination_fee_bps', 100),
                'description' => 'Loan origination fee in basis points.',
            ],
            [
                'key' => 'loans_liquidation_penalty_bps',
                'category' => 'lending',
                'label' => 'Liquidation Penalty (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.liquidation_penalty_bps', 500),
                'description' => 'Penalty fee on collateral liquidation in basis points.',
            ],
            [
                'key' => 'loans_cure_period_hours',
                'category' => 'lending',
                'label' => 'Cure Window (hrs)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.cure_period_hours', 24),
                'description' => 'Grace period in hours after margin call.',
            ],
            [
                'key' => 'loans_stale_price_ttl_minutes',
                'category' => 'lending',
                'label' => 'Stale Valuation TTL (min)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.stale_price_ttl_minutes', 30),
                'description' => 'Max snapshot age permitted for loan origination.',
            ],
            [
                'key' => 'earn_platform_fee_bps',
                'category' => 'lending',
                'label' => 'Earn Platform Fee (bps)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.earn_platform_fee_bps', 1000),
                'description' => 'Platform fee share of accrued Earn yield.',
            ],
            [
                'key' => 'loans_min_ngn_kobo',
                'category' => 'lending',
                'label' => 'Min Loan Principal (kobo)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.min_loan_ngn_kobo', 500000),
                'description' => 'Minimum loan disbursement principal in NGN kobo.',
            ],
            [
                'key' => 'loans_max_ngn_kobo',
                'category' => 'lending',
                'label' => 'Max Loan Principal (kobo)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.max_loan_ngn_kobo', 500000000),
                'description' => 'Maximum loan disbursement principal in NGN kobo.',
            ],
            [
                'key' => 'loans_fallback_rate_kobo_per_very',
                'category' => 'lending',
                'label' => 'Fallback Collateral Rate (kobo/VERY)',
                'value_type' => 'integer',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.lending.fallback_rate_kobo_per_very', 0),
                'description' => 'Admin fallback VERY/NGN valuation in kobo used when live 24h P2P volume has fewer than 3 valid trades or snapshot is stale (0 = disabled).',
            ],

            // --- System ---
            [
                'key' => 'emergency_pause',
                'category' => 'system',
                'label' => 'Global Emergency Pause',
                'value_type' => 'boolean',
                'is_secret' => false,
                'default' => static fn (): string => config('venance.emergency_pause') ? 'true' : 'false',
                'description' => 'Global emergency pause halting new orders and escrow settlements.',
            ],
            [
                'key' => 'initial_market',
                'category' => 'system',
                'label' => 'Initial Market Country Code',
                'value_type' => 'string',
                'is_secret' => false,
                'default' => static fn (): string => (string) config('venance.initial_market', 'NG'),
                'description' => 'ISO-3166 country code for default customer market profiles.',
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function definitionsByKey(): array
    {
        $map = [];
        foreach (self::definitions() as $def) {
            $map[$def['key']] = $def;
        }

        return $map;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        try {
            $raw = SystemSetting::findValue($key);
            if ($raw === null || trim($raw) === '') {
                return $default;
            }

            return filter_var($raw, FILTER_VALIDATE_BOOL);
        } catch (Throwable) {
            return $default;
        }
    }

    public static function int(string $key, int $default = 0): int
    {
        try {
            $raw = SystemSetting::findValue($key);
            if ($raw === null || ! is_numeric(trim($raw))) {
                return $default;
            }

            return (int) $raw;
        } catch (Throwable) {
            return $default;
        }
    }

    public static function string(string $key, string $default = ''): string
    {
        try {
            $raw = SystemSetting::findValue($key);
            if ($raw === null) {
                return $default;
            }

            return $raw;
        } catch (Throwable) {
            return $default;
        }
    }

    public static function secret(string $key, string $default = ''): string
    {
        try {
            return SystemSetting::getSecret($key, $default);
        } catch (Throwable) {
            return $default;
        }
    }

    public static function signerMode(bool $hasRemoteSigner = false): string
    {
        try {
            $dbMode = strtolower(trim((string) (SystemSetting::findValue('escrow_signer_mode') ?? '')));
            if (in_array($dbMode, ['manual', 'remote'], true)) {
                return $dbMode;
            }
        } catch (Throwable) {
            // Fall through to environment/binding default.
        }

        if ($hasRemoteSigner) {
            return 'remote';
        }

        return strtolower((string) config('venance.escrow.signer_mode', 'manual')) === 'remote' && $hasRemoteSigner
            ? 'remote'
            : 'manual';
    }

    public static function activeEscrowAddress(): string
    {
        try {
            $override = trim(SystemSetting::getString('escrow_shared_address', ''));
            if ($override !== '') {
                return strtolower($override);
            }

            $active = EscrowWalletConfiguration::query()->where('is_active', true)->value('address');
            if (is_string($active) && trim($active) !== '') {
                return strtolower(trim($active));
            }
        } catch (Throwable) {
            // Fallback to config if table unavailable in isolated unit tests.
        }

        return strtolower((string) config('venance.escrow.shared_address'));
    }

    public static function earnPoolAddress(): string
    {
        return strtolower(self::string('earn_pool_address', (string) config('venance.lending.earn_pool_address')));
    }

    public static function collateralVaultAddress(): string
    {
        return strtolower(self::string('collateral_vault_address', (string) config('venance.lending.collateral_vault_address')));
    }

    /**
     * Validate and synchronize custody wallet addresses across system_settings, escrow_wallet_configuration, and lending_pools.
     *
     * @param  array<string, string>  $pendingOverrides
     */
    public static function validateAndSyncCustody(array $pendingOverrides): void
    {
        $escrow = strtolower(trim($pendingOverrides['escrow_shared_address'] ?? self::activeEscrowAddress()));
        $earn = strtolower(trim($pendingOverrides['earn_pool_address'] ?? self::earnPoolAddress()));
        $vault = strtolower(trim($pendingOverrides['collateral_vault_address'] ?? self::collateralVaultAddress()));

        foreach ([
            'escrow_shared_address' => $escrow,
            'earn_pool_address' => $earn,
            'collateral_vault_address' => $vault,
        ] as $field => $addr) {
            if (! preg_match('/^0x[0-9a-f]{40}$/', $addr) || $addr === '0x0000000000000000000000000000000000000000') {
                throw ValidationException::withMessages([
                    "settings.{$field}" => ["Setting {$field} must be a valid non-zero EVM 0x address."],
                ]);
            }

            if (app()->environment('production') && in_array($addr, self::PLACEHOLDER_ADDRESSES, true)) {
                throw ValidationException::withMessages([
                    "settings.{$field}" => ["Placeholder address cannot be used for {$field} in production."],
                ]);
            }
        }

        if ($escrow === $earn || $escrow === $vault || $earn === $vault) {
            throw ValidationException::withMessages([
                'custody' => ['P2P escrow, Earn pool, and Collateral vault addresses MUST be strictly distinct and segregated.'],
            ]);
        }

        if (isset($pendingOverrides['escrow_shared_address']) || isset($pendingOverrides['escrow_max_liability_wei']) || isset($pendingOverrides['escrow_high_value_threshold_wei'])) {
            $maxLiab = trim((string) ($pendingOverrides['escrow_max_liability_wei'] ?? self::string('escrow_max_liability_wei', (string) config('venance.escrow.max_liability_wei'))));
            $highVal = trim((string) ($pendingOverrides['escrow_high_value_threshold_wei'] ?? self::string('escrow_high_value_threshold_wei', (string) config('venance.escrow.high_value_threshold_wei'))));

            foreach (['escrow_max_liability_wei' => $maxLiab, 'escrow_high_value_threshold_wei' => $highVal] as $k => $v) {
                if (! preg_match('/^\d+$/', $v)) {
                    throw ValidationException::withMessages(["settings.{$k}" => ["{$k} must be a non-negative integer wei string."]]);
                }
            }

            $active = DB::table('escrow_wallet_configuration')->where('is_active', true)->first();
            if ($active !== null) {
                $existingForNewAddr = DB::table('escrow_wallet_configuration')->where('address', $escrow)->first();
                if ($existingForNewAddr !== null && (int) $existingForNewAddr->id !== (int) $active->id) {
                    DB::table('escrow_wallet_configuration')->where('id', $active->id)->update(['is_active' => false, 'updated_at' => now()]);
                    DB::table('escrow_wallet_configuration')->where('id', $existingForNewAddr->id)->update([
                        'max_liability_wei' => $maxLiab,
                        'high_value_threshold_wei' => $highVal,
                        'is_active' => true,
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('escrow_wallet_configuration')->where('id', $active->id)->update([
                        'address' => $escrow,
                        'max_liability_wei' => $maxLiab,
                        'high_value_threshold_wei' => $highVal,
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        if (isset($pendingOverrides['earn_pool_address'])) {
            DB::table('lending_pools')->where('is_active', true)->update([
                'pool_wallet_address' => $earn,
                'updated_at' => now(),
            ]);
        }
    }
}
