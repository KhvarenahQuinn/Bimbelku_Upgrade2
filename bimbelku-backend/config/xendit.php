<?php

use App\Support\PaymentWindow;

return [
    'enabled' => (bool) env('XENDIT_ENABLED', false),
    'base_url' => rtrim((string) env('XENDIT_BASE_URL', 'https://api.xendit.co'), '/'),
    'secret_key' => env('XENDIT_SECRET_KEY'),
    'webhook_token' => env('XENDIT_WEBHOOK_TOKEN'),
    'country' => env('XENDIT_COUNTRY', 'ID'),
    'currency' => env('XENDIT_CURRENCY', 'IDR'),
    'success_url' => env('XENDIT_SUCCESS_URL', rtrim((string) env('FRONTEND_URL'), '/').'/payment?gateway=success'),
    'cancel_url' => env('XENDIT_CANCEL_URL', rtrim((string) env('FRONTEND_URL'), '/').'/payment?gateway=cancelled'),
    'session_ttl_minutes' => PaymentWindow::MINUTES,
    'payout_api_version' => env('XENDIT_PAYOUT_API_VERSION', '2025-09-01'),
    // Payments API v3 refunds only accept this single api-version value.
    'refund_api_version' => env('XENDIT_REFUND_API_VERSION', '2024-11-11'),
    // Payment Request v3 requires the same dated api-version header.
    'api_version' => env('XENDIT_API_VERSION', '2024-11-11'),
    // Optional comma-separated list of Xendit channel codes enabled for checkout sessions.
    // Used as env fallback for checkoutPolicy(), and sent to POST /sessions only when strict mode is enabled.
    'allowed_payment_channels' => array_values(array_filter(array_map(
        static fn (string $value): string => strtoupper(trim($value)),
        explode(',', (string) env('XENDIT_ALLOWED_PAYMENT_CHANNELS', ''))
    ))),
    'enforce_allowed_payment_channels' => (bool) env('XENDIT_ENFORCE_ALLOWED_PAYMENT_CHANNELS', false),
    // Default active merchant demo channels (canonical codes) used by checkoutPolicy()
    // when neither DB settings nor XENDIT_ALLOWED_PAYMENT_CHANNELS are configured.
    'default_active_payment_channels' => [
        'QRIS',
        'CARDS',
        'GOPAY',
        'DANA',
        'SHOPEEPAY',
        'LINKAJA',
        'JENIUSPAY',
        'OVO',
        'ASTRAPAY',
        'NEXCASH',
        'BCA_VIRTUAL_ACCOUNT',
        'MANDIRI_VIRTUAL_ACCOUNT',
        'BRI_VIRTUAL_ACCOUNT',
        'BNI_VIRTUAL_ACCOUNT',
        'PERMATA_VIRTUAL_ACCOUNT',
        'BSI_VIRTUAL_ACCOUNT',
        'CIMB_VIRTUAL_ACCOUNT',
        'BNC_VIRTUAL_ACCOUNT',
        'BJB_VIRTUAL_ACCOUNT',
        'BSS_VIRTUAL_ACCOUNT',
        'HANA_VIRTUAL_ACCOUNT',
        'MUAMALAT_VIRTUAL_ACCOUNT',
        'DD_MANDIRI',
        'ALFAMART',
        'INDOMARET',
    ],
];
