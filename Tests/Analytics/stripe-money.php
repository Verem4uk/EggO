<?php
declare(strict_types=1);
// Reuse the SDK HTTP fixtures; no Stripe network calls.
require __DIR__ . '/../Payments/fulfillment.php';
$bound = $files->read('checkout-' . $orderId);
$bound['analytics'] = ['consent' => true, 'clientId' => '123.456', 'sessionId' => '123456', 'capturedAt' => time() - 40 * 86400];
$files->write('checkout-' . $orderId, $bound);
$http->responses['/v1/invoices']['data'][0]['lines']['data'][0]['period']['end'] = time() - 30 * 86400;
$http->responses['/v1/payment_intents/pi_month']['latest_charge']['created'] = time() - 40 * 86400;
$http->responses['/v1/payment_intents/pi_month']['latest_charge']['amount_refunded'] = 5000;
$http->responses['/v1/refunds'] = $list([['object' => 'refund', 'id' => 're_old_invoice', 'status' => 'succeeded', 'amount' => 5000, 'created' => time()]]);
$record = $reader->snapshot(['kind' => 'subscription', 'id' => 'sub_one', 'invoiceId' => 'in_one']);
$events = \EggO\Payments\AnalyticsEvents::build($record, 'sandbox');
expect(count($events) === 1 && array_values($events)[0]['events'][0]['name'] === 'refund', 'A refund of an expired month was lost or re-counted as a new purchase');
$isolatedLedger = new MemoryLedger();
$failingAnalytics = new \EggO\Payments\Webhook($files, $isolatedLedger, fn() => ['kind' => 'test', 'id' => 'fixture'], fn() => $purchase,
    function () { throw new RuntimeException('Analytics unavailable'); });
$priorLog = ini_get('error_log'); ini_set('error_log', __DIR__ . '/../../Server/.tools/expected-analytics-errors.log');
$failingAnalytics->handle(['id' => 'evt_reporting_failure', 'type' => 'checkout.session.completed', 'livemode' => false]);
ini_set('error_log', $priorLog);
expect($isolatedLedger->access('alice')['levelExpiresAt'][4] > time(), 'Analytics failure blocked paid access');
echo "PASS: refund of an old invoice and analytics failure isolation. No network calls.\n";
