<?php

return [
    'network_name' => env('VERYCHAIN_NETWORK_NAME', 'Verychain'),
    'chain_id' => (int) env('VERYCHAIN_CHAIN_ID', 4613),
    'chain_id_hex' => '0x'.dechex((int) env('VERYCHAIN_CHAIN_ID', 4613)),
    'native_symbol' => 'VERY',
    'native_decimals' => 18,

    'rpc_url' => rtrim((string) env('VERYCHAIN_RPC_URL', 'https://rpc.verylabs.io'), '/'),
    'fallback_rpc_url' => env('VERYCHAIN_FALLBACK_RPC_URL')
        ? rtrim((string) env('VERYCHAIN_FALLBACK_RPC_URL'), '/')
        : null,
    'rpc_timeout_seconds' => (int) env('VERYCHAIN_RPC_TIMEOUT_SECONDS', 8),
    'confirmations_required' => (int) env('VERYCHAIN_CONFIRMATIONS', 12),

    'veryscan_base_url' => rtrim((string) env('VERYSCAN_BASE_URL', 'https://www.veryscan.io'), '/'),
    'veryscan_timeout_seconds' => (int) env('VERYSCAN_TIMEOUT_SECONDS', 8),
];
