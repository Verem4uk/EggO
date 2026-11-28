<?php
declare(strict_types=1);
require __DIR__ . '/../../Server/private/vendor/autoload.php';
use EggO\Payments\{AccessGrants, FirestoreLedger, JsonFiles, PaymentLedger, Problem, StripePurchases, Webhook};
$checks = 0;
function expect(bool $value, string $message): void { global $checks; $checks++; if (!$value) { throw new RuntimeException($message); } }
function denied(callable $action, string $reason): void {
    try { $action(); } catch (Problem $p) { expect($p->reason === $reason, $p->reason); return; }
    throw new RuntimeException('Expected ' . $reason);
}
final class StripeFixture implements \Stripe\HttpClient\ClientInterface {
    public array $responses = [];
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null) {
        $path = parse_url($absUrl, PHP_URL_PATH);
        if (!isset($this->responses[$path])) { throw new RuntimeException('Unexpected Stripe call: ' . $path); }
        return [json_encode($this->responses[$path], JSON_THROW_ON_ERROR), 200, []];
    }
}
final class MemoryLedger implements PaymentLedger {
    public array $events = [], $purchases = [], $grants = [];
    public function access(string $uid): array { return $this->grants[$uid] ?? AccessGrants::aggregate([]); }
    public function apply(string $eventId, string $uid, string $purchaseId, array $purchase): void {
        if (isset($this->events[$eventId])) { return; }
        $this->purchases[$uid][$purchaseId] = $purchase;
        $this->grants[$uid] = AccessGrants::aggregate($this->purchases[$uid]);
        $this->events[$eventId] = true;
    }
}
$files = new JsonFiles(__DIR__ . '/../../Server/.tools/fulfillment-' . bin2hex(random_bytes(8)));
$http = new StripeFixture();
\Stripe\ApiRequestor::setHttpClient($http);
$reader = new StripePurchases('sk_test_fixture', 'eggo-dfbed', $files);
$orderId = str_repeat('a', 64);
$metadata = ['firebase_project' => 'eggo-dfbed', 'environment' => 'sandbox', 'firebase_uid' => 'alice', 'offer' => 'level_24h', 'order_id' => $orderId];
$files->write('checkout-' . $orderId, ['uid' => 'alice', 'offer' => 'level_24h', 'level' => 4, 'priceId' => 'price_level', 'parameters' => ['customer' => 'cus_alice']]);
$paidAt = time() - 50;
$charge = ['id' => 'ch_one', 'object' => 'charge', 'livemode' => false, 'paid' => true, 'captured' => true,
    'currency' => 'pln', 'amount' => 1000, 'amount_refunded' => 0, 'disputed' => false, 'created' => $paidAt];
$session = ['id' => 'cs_test_one', 'object' => 'checkout.session', 'livemode' => false, 'metadata' => $metadata, 'mode' => 'payment',
    'customer' => 'cus_alice', 'currency' => 'pln', 'amount_total' => 1000, 'payment_status' => 'paid', 'status' => 'complete',
    'line_items' => ['object' => 'list', 'has_more' => false, 'data' => [['price' => ['id' => 'price_level'], 'quantity' => 1]]],
    'payment_intent' => ['id' => 'pi_one', 'status' => 'succeeded', 'latest_charge' => $charge]];
$http->responses['/v1/checkout/sessions/cs_test_one'] = $session;
$target = ['kind' => 'checkout', 'id' => 'cs_test_one'];
$purchase = $reader->snapshot($target);
expect($purchase['uid'] === 'alice' && $purchase['purchase']['level'] === 4, 'Bound wrong buyer or level');
expect($purchase['purchase']['expiresAt'] === $paidAt + 86400, 'Day pass must start at payment, not delivery');
expect(!$purchase['purchase']['revoked'], 'Paid pass not active');
$ledger = new MemoryLedger();
$hook = new Webhook($files, $ledger, fn($event) => $target, $reader->snapshot(...));
$event = ['id' => 'evt_one', 'livemode' => false, 'type' => 'checkout.session.completed'];
$hook->handle($event); $hook->handle($event);
expect(count($ledger->purchases['alice']) === 1, 'Duplicate delivery created a second purchase');
expect($ledger->access('alice')['levelExpiresAt'][4] === $paidAt + 86400, 'Incorrect access');
expect($ledger->access('bob')['levelExpiresAt'][4] === 0, 'Buyer isolation failed');
$http->responses['/v1/checkout/sessions/cs_test_one']['payment_intent']['latest_charge']['amount_refunded'] = 1000;
$hook->handle([...$event, 'id' => 'evt_refund', 'type' => 'charge.refunded']);
expect($ledger->access('alice')['levelExpiresAt'][4] === 0, 'Full refund must revoke');
$hook->handle([...$event, 'id' => 'evt_late_old_delivery']);
expect($ledger->access('alice')['levelExpiresAt'][4] === 0, 'Old event restored a refund');
$http->responses['/v1/checkout/sessions/cs_test_one'] = $session;
$http->responses['/v1/checkout/sessions/cs_test_one']['customer'] = 'cus_bob';
denied(fn() => $reader->snapshot($target), 'invalid_order_binding');
$http->responses['/v1/checkout/sessions/cs_test_one'] = $session;
$http->responses['/v1/checkout/sessions/cs_test_one']['amount_total'] = 10;
denied(fn() => $reader->snapshot($target), 'purchase_amount_mismatch');
$http->responses['/v1/checkout/sessions/cs_test_one'] = $session;
$http->responses['/v1/checkout/sessions/cs_test_one']['payment_status'] = 'unpaid';
expect($reader->snapshot($target)['purchase']['revoked'], 'Unpaid Checkout granted access');
// Two overlapping grants survive revocation of just one payment.
$grants = AccessGrants::aggregate([
    $purchase['purchase'], [...$purchase['purchase'], 'expiresAt' => $paidAt + 90000],
    [...$purchase['purchase'], 'offer' => 'permanent', 'revoked' => true],
    [...$purchase['purchase'], 'offer' => 'permanent', 'environment' => 'live'],
]);
expect($grants['levelExpiresAt'][4] === $paidAt + 90000 && !$grants['permanent'], 'Overlap or environment isolation failed');
// Subscription invoice line periods drive access; failed renewal grants no extra time.
$metaSub = [...$metadata, 'offer' => 'subscription'];
$files->write('checkout-' . $orderId, ['uid' => 'alice', 'offer' => 'subscription', 'level' => null, 'priceId' => 'price_month', 'parameters' => ['customer' => 'cus_alice']]);
$sub = ['id' => 'sub_one', 'object' => 'subscription', 'livemode' => false, 'metadata' => $metaSub, 'customer' => 'cus_alice', 'status' => 'active',
    'cancel_at_period_end' => false, 'items' => ['data' => [['price' => ['id' => 'price_month'], 'quantity' => 1]]]];
$periodEnd = time() + 30 * 86400;
$invoice = ['id' => 'in_one', 'object' => 'invoice', 'livemode' => false, 'amount_paid' => 5000, 'currency' => 'pln',
    'lines' => ['has_more' => false, 'data' => [['pricing' => ['price_details' => ['price' => 'price_month']], 'quantity' => 1, 'period' => ['end' => $periodEnd]]]]];
$list = fn(array $data): array => ['object' => 'list', 'url' => '/v1/fixture', 'has_more' => false, 'data' => $data];
$http->responses['/v1/subscriptions/sub_one'] = $sub;
$http->responses['/v1/invoices'] = $list([$invoice]);
$http->responses['/v1/invoice_payments'] = $list([['id' => 'inpay_one', 'object' => 'invoice_payment', 'amount_paid' => 5000,
    'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_month']]]);
$http->responses['/v1/payment_intents/pi_month'] = ['id' => 'pi_month', 'object' => 'payment_intent', 'status' => 'succeeded',
    'latest_charge' => [...$charge, 'id' => 'ch_month', 'amount' => 5000]];
$subTarget = ['kind' => 'subscription', 'id' => 'sub_one'];
$monthly = $reader->snapshot($subTarget)['purchase'];
expect($monthly['expiresAt'] === $periodEnd && !$monthly['revoked'], 'Paid month not provisioned');
$http->responses['/v1/subscriptions/sub_one']['cancel_at_period_end'] = true;
expect($reader->snapshot($subTarget)['purchase']['expiresAt'] === $periodEnd, 'Cancel renewal removed paid access');
$http->responses['/v1/subscriptions/sub_one']['status'] = 'past_due';
expect($reader->snapshot($subTarget)['purchase']['expiresAt'] === $periodEnd, 'Failed next invoice removed paid period');
$http->responses['/v1/invoices']['data'][0]['lines']['data'][0]['period']['end'] = $periodEnd + 30 * 86400;
expect($reader->snapshot($subTarget)['purchase']['expiresAt'] === $periodEnd + 30 * 86400, 'Renewal did not extend');
$http->responses['/v1/payment_intents/pi_month']['latest_charge']['amount_refunded'] = 5000;
expect($reader->snapshot($subTarget)['purchase']['expiresAt'] === 0, 'Refunded invoice retained access');
$http->responses['/v1/payment_intents/pi_month']['latest_charge']['amount_refunded'] = 0;
$http->responses['/v1/subscriptions/sub_one']['ended_at'] = time() - 1;
expect($reader->snapshot($subTarget)['purchase']['expiresAt'] <= time(), 'Immediate cancellation did not end access');
// Firestore serialization includes false and numeric map keys; round trip must be exact.
$values = ['uid' => 'alice', 'permanent' => false, 'levelExpiresAt' => [3 => 123, 4 => 0]];
$wire = json_decode(json_encode(FirestoreLedger::fields($values)), true);
expect(FirestoreLedger::values($wire) === $values, 'Firestore types changed');
$body = json_encode(['id' => 'evt_signed', 'object' => 'event', 'livemode' => false, 'type' => 'invoice.paid', 'data' => ['object' => ['id' => 'in_one']]]);
$secret = 'whsec_fixture';
$sign = fn(string $body, int $time): string => 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret);
expect(Webhook::verify($body, $sign($body, time()), $secret)['id'] === 'evt_signed', 'Valid signature rejected');
denied(fn() => Webhook::verify($body . ' ', $sign($body, time()), $secret), 'invalid_webhook_signature');
denied(fn() => Webhook::verify($body, $sign($body, time() - 600), $secret), 'invalid_webhook_signature');
$live = str_replace('"livemode":false', '"livemode":true', $body);
denied(fn() => Webhook::verify($live, $sign($live, time()), $secret), 'sandbox_event_required');
$http->responses['/v1/subscriptions'] = $list([['id' => 'sub_existing', 'object' => 'subscription', 'status' => 'active',
    'metadata' => ['firebase_project' => 'eggo-dfbed', 'environment' => 'sandbox'], 'cancel_at_period_end' => false]]);
$http->responses['/v1/checkout/sessions'] = $list([]);
$billing = new \EggO\Payments\Billing(['stripeSecretKey' => 'sk_test_fixture', 'firebaseProjectId' => 'eggo-dfbed'], $files, $ledger);
denied(fn() => $billing->guard('alice', 'subscription', null, 'cus_alice'), 'subscription_already_exists');
denied(fn() => $billing->guard('alice', 'permanent', null, 'cus_alice'), 'cancel_renewal_before_permanent');
$http->responses['/v1/subscriptions']['data'][0]['cancel_at_period_end'] = true;
expect($billing->guard('alice', 'permanent', null, 'cus_alice') === null, 'Permanent purchase should be allowed after canceling renewal');
echo "PASS: $checks fulfillment checks, signed events, duplicate/out-of-order delivery, ownership, expiry, renewal, cancellation, refunds and sandbox isolation. No external payments.\n";
