<?php

/*
|--------------------------------------------------------------------------
| Beauty Flow business rules
|--------------------------------------------------------------------------
| Every tunable business rule lives here and is driven by environment
| variables so it can be changed per deployment without code changes.
*/

return [
    'currency' => env('BF_CURRENCY', 'LKR'),

    // Frontend base URL (used for links in e-mails and verification redirects)
    'frontend_url' => rtrim(env('FRONTEND_URL', 'http://localhost:5173'), '/'),

    // Inventory automation
    'expiry_alert_days' => (int) env('BF_EXPIRY_ALERT_DAYS', 30),
    'default_reorder_level' => (int) env('BF_DEFAULT_REORDER_LEVEL', 10),

    // Checkout
    'shipping_fee' => (float) env('BF_SHIPPING_FEE', 350),
    'free_shipping_threshold' => (float) env('BF_FREE_SHIPPING_THRESHOLD', 10000),
    'max_quantity_per_line' => (int) env('BF_MAX_QTY_PER_LINE', 20),

    // Comma-separated extra addresses that receive stock alerts (admins always do)
    'alert_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('BF_ALERT_EMAILS', ''))))),

    // Initial administrator created by `php artisan beautyflow:create-admin` / the seeder
    'initial_admin' => [
        'name' => env('ADMIN_NAME', 'Administrator'),
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],
];
