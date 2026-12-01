<?php
declare(strict_types=1);
// Read-only catalogue inspection. Never print keys or customer information.
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $config = require __DIR__ . '/../private/config.php';
    $api = new \Stripe\StripeClient($config['stripeSecretKey']);
    if (!str_starts_with($config['stripeSecretKey'], 'sk_test_')) throw new RuntimeException('sandbox required');
    foreach ($api->products->all(['active' => true, 'limit' => 100, 'expand' => ['data.default_price']])->autoPagingIterator() as $product) {
        if (stripos($product->name, 'eggo') === false) continue;
        $p = $product->default_price;
        echo json_encode(['name'=>$product->name, 'productId'=>$product->id, 'priceId'=>$p->id ?? null,
            'amount'=>$p->unit_amount ?? null, 'currency'=>$p->currency ?? null,
            'interval'=>$p->recurring->interval ?? null, 'livemode'=>$product->livemode], JSON_UNESCAPED_UNICODE) . "\n";
    }
} catch (Throwable $e) { fwrite(STDERR, 'Inspection failed: '.get_class($e)."\n"); exit(1); }
