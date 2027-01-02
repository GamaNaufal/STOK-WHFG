<?php

return [
    // Display data only. Never change the session or inventory lock store here.
    'enabled' => env('READ_CACHE_ENABLED', true),
    'store' => env('READ_CACHE_STORE') ?: null,
    'ttl' => [
        'parts' => (int) env('READ_CACHE_PARTS', 3600),
        'customers' => (int) env('READ_CACHE_CUSTOMERS', 1800),
        'locations' => (int) env('READ_CACHE_LOCATIONS', 3600),
        'sidebar' => (int) env('READ_CACHE_SIDEBAR', 30),
        'dashboard' => (int) env('READ_CACHE_DASHBOARD', 15),
        'shipments' => (int) env('READ_CACHE_SHIPMENTS', 30),
        'operators' => (int) env('READ_CACHE_OPERATORS', 300),
        'notices' => min(2, (int) env('READ_CACHE_NOTICES', 2)),
        'expiry' => min(60, (int) env('READ_CACHE_EXPIRY', 45)),
    ],
];
