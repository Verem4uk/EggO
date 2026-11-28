<?php
declare(strict_types=1);
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $config = require __DIR__ . '/../private/config.php';
    $config['firebaseProjectId'] = 'eggo-integration';
    $catalogue = json_decode(file_get_contents(__DIR__ . '/../../Firebase/stripe-products.sandbox.json'), true);
    $gateway = new \EggO\Payments\StripeApi($config['stripeSecretKey']);
    $stripe = new \Stripe\StripeClient($config['stripeSecretKey']);
    $checkout = new \EggO\Payments\Checkout($catalogue, $config, $gateway,
        new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/checkout-integration-' . bin2hex(random_bytes(8))));
    foreach (['level_24h' => 3, 'subscription' => null, 'permanent' => null] as $offer => $level) {
        $result = $checkout->create('eggo-checkout-test-' . bin2hex(random_bytes(8)), [
            'offer' => $offer, 'level' => $level, 'locale' => 'ru', 'requestId' => bin2hex(random_bytes(16))]);
        $stripe->checkout->sessions->expire($result['checkoutSessionId']);
        echo 'PASS: actual sandbox Checkout parameters for ' . $offer . "; session expired, no charge.\n";
    }
} catch (\Stripe\Exception\ApiErrorException $error) {
    $details = $error->getError();
    foreach (['code', 'param'] as $field) {
        $value = $details->{$field} ?? '';
        if (is_string($value) && preg_match('/^[a-zA-Z_0-9\[\]]{1,120}$/D', $value)) { fwrite(STDERR, $field . ': ' . $value . "\n"); }
    }
    fwrite(STDERR, 'Stripe Checkout test failed (' . get_class($error) . ").\n"); exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Checkout test failed (' . get_class($error) . ").\n"); exit(1);
}
