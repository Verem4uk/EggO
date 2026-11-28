<?php
declare(strict_types=1);

// Copy to config.php only in the private directory on the hosting.
// Never put this file with real credentials in Git or the public www directory.
return [
    'checkoutEnabled' => false,
    'firebaseProjectId' => 'eggo-dfbed',
    'stripeSecretKey' => '', // Sandbox sk_test_... or suitably permissioned rk_test_...
    'allowedOrigins' => ['https://verlema.life', 'https://www.verlema.life'],
    'successUrl' => 'https://verlema.life/EggO/api/checkout-return.html?result=returned&session_id={CHECKOUT_SESSION_ID}',
    'cancelUrl' => 'https://verlema.life/EggO/api/checkout-return.html?result=cancelled',
    'cataloguePath' => __DIR__ . '/stripe-products.sandbox.json',
    'dataDirectory' => __DIR__ . '/var/sandbox',
];
