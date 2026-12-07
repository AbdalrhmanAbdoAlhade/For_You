<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter([
        env('FRONTEND_URL'),
        env('ADMIN_URL'),
        'https://foryousite.vercel.app',
        'https://for-you-market-admin.vercel.app',
        'http://localhost:3000',
        'http://localhost:5173',
    ])),

    // preview deployments على Vercel
    'allowed_origins_patterns' => [
        '#^https://foryousite[a-z0-9-]*\.vercel\.app$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // الـ API بالتوكن (Bearer) مش كوكيز، فمش محتاجين credentials
    'supports_credentials' => false,
];