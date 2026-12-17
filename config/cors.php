<?php

$origins = array_values(array_filter(array_map(
    static fn (string $origin): string => trim($origin),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173,http://localhost:5174,http://127.0.0.1:5174,http://localhost:5175,http://127.0.0.1:5175,https://venance.pages.dev,https://venanceapp.pages.dev,https://venanceadmin.pages.dev,https://venance.cc,https://app.venance.cc,https://admin.venance.cc')),
)));

$originPatterns = filter_var(env('CORS_ALLOW_PAGES_PREVIEW_PATTERNS', true), FILTER_VALIDATE_BOOL)
    ? ['#^https://([a-z0-9-]+\.)?pages\.dev$#i']
    : [];

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => $originPatterns,

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Idempotency-Key', 'X-Requested-With'],

    'exposed_headers' => ['X-Request-Id'],

    'max_age' => 3600,

    'supports_credentials' => false,
];
