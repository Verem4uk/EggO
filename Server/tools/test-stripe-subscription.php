<?php
declare(strict_types=1);
// Creates only sandbox integration fixtures under a distinct project metadata tag,
// so the real EggO webhook ignores them. Always attempts to cancel the test subscription.
require __DIR__ . '/../private/vendor/autoload.php';
$stripe = null; $subscriptionId = null;
try {
    $config = require __DIR__ . '/../private/config.php';
    if (!preg_match('/^sk_test_[A-Za-z0-9]+$/D', $config['stripeSecretKey'])) { throw new RuntimeException('Sandbox required'); }
    $stripe = new \Stripe\StripeClient($config['stripeSecretKey']);
    $catalogue = json_decode(file_get_contents(__DIR__ . '/../../Firebase/stripe-products.sandbox.json'), true);
    $product = $stripe->products->retrieve($catalogue['offers']['subscription']['productId'], ['expand' => ['default_price']]);
    $price = $product->default_price;
    if ($price->livemode !== false || $price->unit_amount !== 5000 || $price->currency !== 'pln') { throw new RuntimeException('Catalogue mismatch'); }
    $run = bin2hex(random_bytes(8));
    $uid = 'eggo-stripe-integration-' . $run;
    $tag = 'eggo-integration';
    $orderId = hash('sha256', $uid);
    $metadata = ['firebase_project' => $tag, 'environment' => 'sandbox', 'firebase_uid' => $uid, 'offer' => 'subscription', 'order_id' => $orderId];
    $customer = $stripe->customers->create(['description' => 'EggO sandbox integration fixture ' . $run,
        'metadata' => ['source' => 'eggo-integration'], 'payment_method' => 'pm_card_visa',
        'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);
    $files = new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/stripe-integration-' . $run);
    $files->write('checkout-' . $orderId, ['uid' => $uid, 'offer' => 'subscription', 'level' => null,
        'priceId' => $price->id, 'parameters' => ['customer' => $customer->id]]);
    $subscription = $stripe->subscriptions->create(['customer' => $customer->id,
        'items' => [['price' => $price->id]], 'metadata' => $metadata]);
    $subscriptionId = $subscription->id;
    $reader = new \EggO\Payments\StripePurchases($config['stripeSecretKey'], $tag, $files);
    $target = ['kind' => 'subscription', 'id' => $subscriptionId];
    $first = $reader->snapshot($target);
    if ($first['purchase']['revoked'] || $first['purchase']['expiresAt'] <= time()) { throw new RuntimeException('Paid subscription not granted'); }
    echo "PASS: real Stripe sandbox subscription, invoice/payment/charge retrieval and paid period validation.\n";
    $stripe->subscriptions->update($subscriptionId, ['cancel_at_period_end' => true]);
    $cancel = $reader->snapshot($target);
    if (!$cancel['purchase']['cancelAtPeriodEnd'] || $cancel['purchase']['expiresAt'] !== $first['purchase']['expiresAt']) {
        throw new RuntimeException('Cancel at period end lost access');
    }
    echo "PASS: cancellation of renewal preserves the already paid month.\n";
    $invoicePayments = $stripe->invoicePayments->all(['invoice' => $subscription->latest_invoice, 'status' => 'paid', 'limit' => 100]);
    $intent = $invoicePayments->data[0]->payment->payment_intent;
    $stripe->refunds->create(['payment_intent' => $intent]);
    $refund = $reader->snapshot($target);
    if ($refund['purchase']['expiresAt'] !== 0) { throw new RuntimeException('Refund did not remove access'); }
    echo "PASS: full refund of the sandbox invoice removes subscription access. No real money charged.\n";
} catch (\EggO\Payments\Problem $error) {
    fwrite(STDERR, 'Stripe integration failed: ' . $error->reason . ".\n"); $failed = true;
} catch (Throwable $error) {
    // Do not print Stripe exception messages, keys, or full API responses.
    fwrite(STDERR, 'Stripe integration failed (' . get_class($error) . ").\n"); $failed = true;
} finally {
    if ($stripe && $subscriptionId) {
        try { $stripe->subscriptions->cancel($subscriptionId); echo "Test subscription canceled.\n"; }
        catch (Throwable) { fwrite(STDERR, "Test subscription cleanup requires attention.\n"); $failed = true; }
    }
}
exit(!empty($failed) ? 1 : 0);
