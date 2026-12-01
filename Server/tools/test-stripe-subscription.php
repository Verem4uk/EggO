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
    $offer = ($argv[1] ?? '') === 'annual' ? 'annual' : 'subscription';
    $discounted = ($argv[2] ?? '') === 'welcome';
    $base = $catalogue['offers'][$offer]['amountMinor'];
    $amount = $discounted ? intdiv($base, 2) : $base;
    $product = $stripe->products->retrieve($catalogue['offers'][$offer]['productId'], ['expand' => ['default_price']]);
    $price = $product->default_price;
    if ($price->livemode !== false || $price->unit_amount !== $base || $price->currency !== 'pln' || $price->recurring->interval !== $catalogue['offers'][$offer]['recurringInterval']) { throw new RuntimeException('Catalogue mismatch'); }
    $run = bin2hex(random_bytes(8));
    $uid = 'eggo-stripe-integration-' . $run;
    $tag = 'eggo-integration';
    $orderId = hash('sha256', $uid);
    $metadata = ['firebase_project' => $tag, 'environment' => 'sandbox', 'firebase_uid' => $uid, 'offer' => $offer, 'order_id' => $orderId];
    $customer = $stripe->customers->create(['description' => 'EggO sandbox integration fixture ' . $run,
        'metadata' => ['source' => 'eggo-integration'], 'payment_method' => 'pm_card_visa',
        'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);
    $files = new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/stripe-integration-' . $run);
    $files->write('checkout-' . $orderId, ['uid' => $uid, 'offer' => $offer, 'level' => null,
        'baseAmountMinor'=>$base, 'amountMinor'=>$amount, 'analytics'=>['consent'=>true,'clientId'=>'123.456','sessionId'=>'123','capturedAt'=>time()],
        'priceId' => $price->id, 'parameters' => ['customer' => $customer->id]]);
    $args = ['customer' => $customer->id, 'items' => [['price' => $price->id]], 'metadata' => $metadata];
    if ($discounted) {
        $emptyLedger = new class implements \EggO\Payments\PaymentLedger {
            public function access(string $uid): array {return \EggO\Payments\AccessGrants::aggregate([]);}
            public function apply(string $e, string $u, string $p, array $v): void {}
        };
        $billing = new \EggO\Payments\Billing($config, $files, $emptyLedger);
        $args['discounts'] = [['coupon'=>$billing->welcomeCoupon()]];
    }
    $subscription = $stripe->subscriptions->create($args);
    $subscriptionId = $subscription->id;
    $reader = new \EggO\Payments\StripePurchases($config['stripeSecretKey'], $tag, $files);
    $target = ['kind' => 'subscription', 'id' => $subscriptionId];
    $first = $reader->snapshot($target);
    if ($first['purchase']['revoked'] || $first['purchase']['expiresAt'] <= time()) { throw new RuntimeException('Paid subscription not granted'); }
    echo "PASS: real Stripe sandbox subscription, invoice/payment/charge retrieval and paid period validation.\n";
    $invoice = $stripe->invoices->retrieve($subscription->latest_invoice);
    if ($invoice->amount_paid !== $amount || count($first['transactions']) !== 1 || $first['transactions'][0]['amountMinor'] !== $amount) {
        throw new RuntimeException('Discounted price or revenue mismatch');
    }
    $aggregate = \EggO\Payments\AccessGrants::aggregate([$first['purchase']]);
    if ($aggregate['permanent'] || $aggregate['subscriptionExpiresAt'] !== $first['purchase']['expiresAt']) throw new RuntimeException('Subscription became permanent');
    echo "PASS: $offer paid amount $amount minor PLN; exact revenue and expiring access.\n";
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
