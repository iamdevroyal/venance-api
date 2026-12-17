<?php

return [
    'initial_market' => env('VENANCE_INITIAL_MARKET', 'NG'),

    'auth' => [
        'otp_enabled' => env('VENANCE_OTP_ENABLED') !== null
            ? filter_var(env('VENANCE_OTP_ENABLED'), FILTER_VALIDATE_BOOL)
            : null,
        'otp_ttl_minutes' => (int) env('VENANCE_OTP_TTL_MINUTES', 10),
        'otp_driver' => env('VENANCE_OTP_DRIVER', 'log'),
        'pin_max_attempts' => (int) env('VENANCE_PIN_MAX_ATTEMPTS', 5),
        'pin_lockout_minutes' => (int) env('VENANCE_PIN_LOCKOUT_MINUTES', 15),
        'termii' => [
            'base_url' => rtrim((string) env('TERMII_BASE_URL', 'https://api.ng.termii.com'), '/'),
            'api_key' => env('TERMII_API_KEY', ''),
            'sender_id' => env('TERMII_SENDER_ID', 'Venance'),
            'channel' => env('TERMII_CHANNEL', 'dnd'),
        ],
    ],

    'wallet' => [
        'max_active_per_user' => (int) env('VENANCE_WALLET_MAX_ACTIVE_PER_USER', 1),
        'change_cooldown_hours' => (int) env('VENANCE_WALLET_CHANGE_COOLDOWN_HOURS', 4),
        'poll_interval_seconds' => (int) env('VENANCE_WALLET_POLL_INTERVAL_SECONDS', 30),
        'balance_cache_ttl_seconds' => (int) env('VENANCE_WALLET_BALANCE_CACHE_TTL_SECONDS', 15),
    ],

    'escrow' => [
        'shared_address' => strtolower((string) env('ESCROW_SHARED_ADDRESS', '0x000000000000000000000000000000000000e5c0')),
        'max_liability_wei' => (string) env('ESCROW_MAX_LIABILITY_WEI', '100000000000000000000000'),
        'high_value_threshold_wei' => (string) env('ESCROW_HIGH_VALUE_THRESHOLD_WEI', '5000000000000000000000'),
        'signer_mode' => env('ESCROW_SIGNER_MODE', 'manual'), // manual | remote
    ],

    'p2p' => [
        'fee_bps' => (int) env('P2P_FEE_BPS', 50), // 0.50% deducted from released VERY
        'min_order_wei' => (string) env('P2P_MIN_ORDER_WEI', '1000000000000000000'), // 1 VERY
        'deposit_deadline_minutes' => (int) env('P2P_DEPOSIT_DEADLINE_MINUTES', 30),
        'payment_deadline_minutes' => (int) env('P2P_PAYMENT_DEADLINE_MINUTES', 30),
        'refund_gas_deduction_wei' => (string) env('P2P_REFUND_GAS_DEDUCTION_WEI', '21000000000000'),
    ],

    'payment' => [
        'bank_resolver_driver' => env('VENANCE_BANK_RESOLVER_DRIVER', 'local'),
        'gateway_driver' => env('VENANCE_PAYMENT_GATEWAY_DRIVER', 'sandbox'), // sandbox | paystack
        'paystack_base_url' => rtrim((string) env('PAYSTACK_BASE_URL', 'https://api.paystack.co'), '/'),
        'paystack_public_key' => env('PAYSTACK_PUBLIC_KEY', ''),
        'paystack_secret_key' => env('PAYSTACK_SECRET_KEY', ''),
    ],

    'swaps' => [
        'enabled' => filter_var(env('SWAPS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'quote_ttl_seconds' => (int) env('SWAPS_QUOTE_TTL_SECONDS', 30),
        'fee_bps' => (int) env('SWAPS_FEE_BPS', 50),
        'min_kyc_tier' => (int) env('SWAPS_MIN_KYC_TIER', 1),
        'min_very_wei' => (string) env('SWAPS_MIN_VERY_WEI', '1000000000000000000'),
        'max_very_wei' => (string) env('SWAPS_MAX_VERY_WEI', '5000000000000000000000'),
        'max_deviation_bps' => (int) env('SWAPS_MAX_DEVIATION_BPS', 500),
    ],

    'store' => [
        'enabled' => filter_var(env('STORE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'fee_bps' => (int) env('STORE_FEE_BPS', 150),
        'min_kyc_tier' => (int) env('STORE_MIN_KYC_TIER', 1),
        'payment_ttl_minutes' => (int) env('STORE_PAYMENT_TTL_MINUTES', 15),
        'max_order_kobo' => (int) env('STORE_MAX_ORDER_KOBO', 10000000), // 100,000 NGN
        'provider_driver' => env('STORE_PROVIDER_DRIVER', 'sandbox'), // sandbox | vtpass | reloadly | hybrid
        'timeout_seconds' => (int) env('STORE_TIMEOUT_SECONDS', 15),
        'webhook_secret' => env('STORE_WEBHOOK_SECRET', ''),
        'vtpass' => [
            'base_url' => env('STORE_VTPASS_BASE_URL', 'https://sandbox.vtpass.com/api'),
            'api_key' => env('STORE_VTPASS_API_KEY', ''),
            'secret_key' => env('STORE_VTPASS_SECRET_KEY', ''),
        ],
        'reloadly' => [
            'base_url' => env('STORE_RELOADLY_BASE_URL', 'https://topups-sandbox.reloadly.com'),
            'client_id' => env('STORE_RELOADLY_CLIENT_ID', ''),
            'client_secret' => env('STORE_RELOADLY_CLIENT_SECRET', ''),
        ],
    ],

    'lending' => [
        'earn_enabled' => filter_var(env('EARN_ENABLED', false), FILTER_VALIDATE_BOOL),
        'loans_enabled' => filter_var(env('LOANS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'earn_pool_address' => strtolower((string) env('EARN_POOL_ADDRESS', '0x000000000000000000000000000000000000ea01')),
        'collateral_vault_address' => strtolower((string) env('COLLATERAL_VAULT_ADDRESS', '0x000000000000000000000000000000000000c011')),
        'min_kyc_tier' => (int) env('LENDING_MIN_KYC_TIER', 1),
        'initial_ltv_bps' => (int) env('LOANS_INITIAL_LTV_BPS', 5000),
        'margin_call_ltv_bps' => (int) env('LOANS_MARGIN_CALL_LTV_BPS', 6500),
        'liquidation_ltv_bps' => (int) env('LOANS_LIQUIDATION_LTV_BPS', 7500),
        'base_apr_bps' => (int) env('LOANS_BASE_APR_BPS', 1800),
        'origination_fee_bps' => (int) env('LOANS_ORIGINATION_FEE_BPS', 100),
        'liquidation_penalty_bps' => (int) env('LOANS_LIQUIDATION_PENALTY_BPS', 500),
        'cure_period_hours' => (int) env('LOANS_CURE_PERIOD_HOURS', 24),
        'stale_price_ttl_minutes' => (int) env('LOANS_STALE_PRICE_TTL_MINUTES', 30),
        'earn_platform_fee_bps' => (int) env('EARN_PLATFORM_FEE_BPS', 1000),
        'min_loan_ngn_kobo' => (int) env('LOANS_MIN_NGN_KOBO', 500000), // 5,000 NGN
        'max_loan_ngn_kobo' => (int) env('LOANS_MAX_NGN_KOBO', 500000000), // 5,000,000 NGN
        'fallback_rate_kobo_per_very' => (int) env('LOANS_FALLBACK_RATE_KOBO_PER_VERY', 0),
    ],

    'oracle' => [
        'very_reference_usd_micros' => (int) env('VERY_REFERENCE_USD_MICROS', 3500),
        'veryscan_price_sync_enabled' => filter_var(env('VERYSCAN_PRICE_SYNC_ENABLED', true), FILTER_VALIDATE_BOOL),
        'p2p_price_band_mode' => strtolower((string) env('P2P_PRICE_BAND_MODE', 'collar')),
        'p2p_price_collar_bps' => (int) env('P2P_PRICE_COLLAR_BPS', 3500),
        'manual_usd_ngn_kobo' => (int) env('ORACLE_MANUAL_USD_NGN_KOBO', 0),
        'last_usd_ngn_kobo' => (int) env('ORACLE_LAST_USD_NGN_KOBO', 136925),
    ],

    'emergency_pause' => filter_var(env('VENANCE_EMERGENCY_PAUSE', false), FILTER_VALIDATE_BOOL),
];
