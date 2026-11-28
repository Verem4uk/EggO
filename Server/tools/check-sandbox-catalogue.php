<?php
declare(strict_types=1);

// Read-only Stripe check. Loads a locally saved sandbox key without displaying
// it, creates no Checkout/customer/payment, and changes no hosted configuration.
require __DIR__ . '/../private/vendor/autoload.php';

try {
    $config = require __DIR__ . '/../private/config.php';
    $catalogue = json_decode(file_get_contents(__DIR__ . '/../../Firebase/stripe-products.sandbox.json'), true, 32, JSON_THROW_ON_ERROR);
    $stripe = new \EggO\Payments\StripeApi($config['stripeSecretKey']);
    $files = new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/catalogue-check');
    $checkout = new \EggO\Payments\Checkout($catalogue, $config, $stripe, $files);
    $validatePrice = new ReflectionMethod($checkout, 'validatedPrice');
    $results = [];
    foreach ($catalogue['offers'] as $offer => $expected) {
        $priceId = $validatePrice->invoke($checkout, $expected);
        $results[] = ['offer' => $offer, 'priceId' => $priceId, 'amountMinor' => $expected['amountMinor'], 'currency' => 'pln'];
    }
    echo json_encode(['verified' => true, 'environment' => 'sandbox', 'offers' => $results], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (\EggO\Payments\Problem $failure) {
    fwrite(STDERR, 'Catalogue check failed: ' . $failure->reason . ". No payments were created.\n");
    exit(1);
} catch (Throwable $failure) {
    // Never print exception messages/trace, API responses or the key.
    fwrite(STDERR, 'Catalogue check failed (' . get_class($failure) . "). No payments were created.\n");
    exit(1);
}
