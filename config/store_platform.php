<?php

/**
 * WPSaleHub store product line. Separate from WooEasyLife package_hubs:
 * a missing row here means a legacy plugin customer, and their quota is unchanged.
 *
 * Paid limits are null ("not capped") until the owner sets them. Do not invent prices.
 */
return [
    'provision_secret' => env('STORE_PROVISION_SECRET', ''),
    'sso_secret' => env('STORE_SSO_SECRET', ''),
    // Comma-separated caller ids. Empty allowlist fails closed.
    'allowlist' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('STORE_PROVISION_ALLOWLIST', ''))
    ))),
    'timestamp_skew' => 300,
    'sso_ttl' => 60,
    'license_reveal_minutes' => 10,
    'platform_domain' => env('STORE_PLATFORM_DOMAIN', 'wooeasylife.test'),
    'scheme' => env('STORE_PLATFORM_SCHEME', 'https'),
    // stub = no SSH and no create-store.sh. A VPS driver is intentionally not implemented.
    'provision_driver' => env('STORE_PROVISION_DRIVER', 'stub'),

    'plans' => [
        'free' => [
            'name' => 'Free',
            'product_limit' => 20,
            'orders_per_month' => 100,
            'staff_limit' => 1,
            'fraud_checks_per_month' => 30,
            'grace_days' => 3,
            'custom_domain' => false,
        ],
        'paid' => [
            'name' => 'Paid',
            'product_limit' => null,
            'orders_per_month' => null,
            'staff_limit' => null,
            'fraud_checks_per_month' => null,
            'grace_days' => 0,
            'custom_domain' => true,
        ],
    ],
];
