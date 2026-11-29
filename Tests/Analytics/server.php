<?php
declare(strict_types=1);
require __DIR__ . '/../../Server/private/vendor/autoload.php';
use EggO\Payments\{AnalyticsContext, AnalyticsEvents, AnalyticsOutbox, Problem};
$checks = 0;
function verify(bool $condition, string $message): void { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
$now = time();
$context = AnalyticsContext::parse(['consent' => true, 'clientId' => '123.456', 'sessionId' => '123456']);
verify($context['capturedAt'] > 0, 'Context must use server time');
$wire = \EggO\Payments\CheckoutRequest::parse(['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer fixture'], json_encode(['analytics' => ['consent' => true, 'clientId' => '9999.' . $now, 'sessionId' => (string)$now]], JSON_THROW_ON_ERROR));
$wireContext = AnalyticsContext::parse($wire['input']['analytics']);
verify($wireContext['clientId'] === '9999.' . $now && $wireContext['sessionId'] === (string)$now,
    'Valid analytics object from real HTTP JSON was rejected');
foreach ([['consent' => false], ['consent' => true, 'clientId' => 'alice@example.com', 'sessionId' => '1'],
    ['consent' => true, 'clientId' => '123.456', 'sessionId' => '1', 'price' => 1]] as $bad) {
    try { AnalyticsContext::parse($bad); throw new RuntimeException('Bad context accepted'); }
    catch (Problem $error) { verify($error->reason === 'invalid_analytics_context', 'Bad context rejection'); }
}
$transaction = ['id' => 'in_test_one', 'offer' => 'subscription', 'level' => 0, 'amountMinor' => 5000, 'paidAt' => $now - 30,
    'refunds' => [['id' => 're_test_one', 'amountMinor' => 1200, 'created' => $now - 10]]];
$record = ['analytics' => $context, 'transactions' => [$transaction]];
$events = AnalyticsEvents::build($record, 'sandbox', $now);
verify(count($events) === 2, 'Purchase and partial refund required');
$payloads = array_values($events);
verify($payloads[0]['events'][0]['params']['value'] == 50 && $payloads[1]['events'][0]['params']['value'] == 12, 'Wrong currency minor units');
verify($payloads[0]['events'][0]['params']['transaction_id'] === $payloads[1]['events'][0]['params']['transaction_id'], 'Refund lost original transaction');
verify(AnalyticsEvents::build(['transactions' => [$transaction]], 'sandbox') === [], 'No consent/context must mean no analytics');
verify(AnalyticsEvents::build(['analytics' => $context, 'transactions' => [[...$transaction, 'amountMinor' => 1]]], 'sandbox') === [], 'Price mismatch accepted');
$renewal = AnalyticsEvents::build(['analytics' => [...$context, 'capturedAt' => $now - 31 * 86400], 'transactions' => [[...$transaction, 'id' => 'in_renewal']]], 'sandbox');
verify(!isset(array_values($renewal)[0]['events'][0]['params']['session_id']), 'Renewal must not revive a month-old browsing session');
verify(array_keys($renewal)[0] !== array_keys($events)[0], 'Separate invoices must have separate transaction IDs');
$directory = __DIR__ . '/../../Server/.tools/analytics-outbox-' . bin2hex(random_bytes(8));
$sent = [];
$config = ['enabled' => true, 'environment' => 'sandbox', 'measurementId' => 'G-TEST123', 'apiSecret' => 'test_secret_only'];
$outbox = new AnalyticsOutbox($directory, $config, 'sandbox', function ($payload, $validationOnly) use (&$sent): bool {
    verify($validationOnly === true, 'Sandbox must use validation-only endpoint'); $sent[] = $payload; return true;
});
$outbox->record($record); $outbox->record($record);
verify(count($sent) === 2, 'Duplicate Stripe delivery double-counted revenue');
$disabled = new AnalyticsOutbox($directory . '/disabled', ['enabled' => false], 'sandbox', function () { throw new RuntimeException('Should not send'); });
$disabled->record($record);
verify(count(glob($directory . '/disabled/*.json')) === 2, 'Disabled reporting should retain eligible events for later');
$broken = new AnalyticsOutbox($directory . '/broken', $config, 'sandbox', fn() => false);
$broken->record($record);
foreach (glob($directory . '/broken/*.json') as $file) {
    $entry = json_decode(file_get_contents($file), true);
    verify($entry['state'] === 'pending' && $entry['attempts'] === 1, 'Network failure lost a queued event');
}
echo "PASS: $checks server analytics checks; consent, verified amounts, per-invoice IDs, refunds, retries, duplicate protection and sandbox isolation. No network calls.\n";
