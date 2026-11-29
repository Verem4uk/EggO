<?php
declare(strict_types=1);
require __DIR__ . '/../../Server/private/vendor/autoload.php';
use EggO\Payments\{CheckoutStatus, JsonFiles, PaymentLedger, Problem};
$checks = 0;
function ok(bool $value, string $message): void { global $checks; $checks++; if (!$value) throw new RuntimeException($message); }
function denied(callable $fn, string $reason): void {
    try { $fn(); } catch (Problem $e) { ok($e->reason === $reason, $e->reason); return; }
    throw new RuntimeException('Expected rejection: ' . $reason);
}
$files = new JsonFiles(__DIR__ . '/../../Server/.tools/return-tests-' . bin2hex(random_bytes(6)));
$ledger = new class implements PaymentLedger {
    public array $grants = [];
    public function access(string $uid): array { return $this->grants; }
    public function apply(string $eventId, string $uid, string $purchaseId, array $purchase): void { throw new RuntimeException('Return endpoint must never grant access'); }
};
$id = str_repeat('a', 64);
$order = ['uid' => 'alice', 'offer' => 'level_24h', 'level' => 4, 'locale' => 'pl', 'expiresAt' => time()+3600,
    'response' => ['checkoutSessionId' => 'cs_test_one'], 'parameters' => ['customer' => 'cus_alice']];
$files->write('checkout-' . $id, $order);
$session = ['id' => 'cs_test_one', 'livemode' => false, 'metadata' => ['order_id' => $id, 'firebase_uid' => 'alice'],
    'customer' => 'cus_alice', 'status' => 'open', 'payment_status' => 'unpaid'];
$record = ['uid' => 'alice', 'purchase' => ['offer' => 'level_24h', 'level' => 4, 'revoked' => false, 'expiresAt' => time()+86000]];
$expired = 0; $race = false;
$service = new CheckoutStatus($files, $ledger, function($sid) use (&$session) { return $session; },
    function($sid) use (&$session, &$expired, &$race) {
        $expired++;
        if ($race) { $session['status']='complete'; $session['payment_status']='paid'; throw new \Stripe\Exception\InvalidRequestException('already complete'); }
        $session['status']='expired'; return $session;
    }, function($target) use (&$record) { return $record; });
$input = ['orderId' => $id, 'cancel' => false];
ok($service->read('alice', $input)['state'] === 'pending', 'URL alone must not claim success');
denied(fn() => $service->read('bob', $input), 'checkout_not_found');
denied(fn() => $service->read('alice', ['orderId' => '../config']), 'invalid_return_request');
denied(fn() => $service->read('alice', ['orderId' => $id, 'sessionId' => 'cs_test_other']), 'checkout_not_found');
denied(fn() => $service->read('alice', ['orderId' => $id, 'cancel' => 'yes']), 'invalid_return_request');
$session['livemode']=true; denied(fn() => $service->read('alice', $input), 'checkout_not_found'); $session['livemode']=false;
$session['status']='complete'; $session['payment_status']='paid';
ok($service->read('alice', $input)['state'] === 'pending', 'Paid Stripe session must wait for webhook fulfillment');
$ledger->grants=['levelExpiresAt' => [3 => $record['purchase']['expiresAt']]];
ok($service->read('alice', $input)['state'] === 'pending', 'Other level grant is insufficient');
$ledger->grants=['levelExpiresAt' => [4 => $record['purchase']['expiresAt']]];
$result=$service->read('alice', $input);
ok($result['state'] === 'success' && $result['level'] === 4 && $result['locale'] === 'pl', 'Verified purchase and matching saved grant');
$record['purchase']['revoked']=true;
ok($service->read('alice', $input)['state'] === 'unavailable', 'Refunded purchase must never celebrate');
$record['purchase']['revoked']=false;
$record['purchase']['expiresAt']=time()-1;
ok($service->read('alice', $input)['state'] === 'unavailable', 'Old return cannot revive expired day pass');
$record['purchase']['expiresAt']=time()+86000;
$session['status']='open'; $session['payment_status']='unpaid';
ok($service->read('alice', ['orderId'=>$id, 'cancel'=>true])['state'] === 'cancelled' && $expired === 1, 'Cancel expires unpaid session');
ok($files->read('checkout-'.$id)['expiresAt'] < time(), 'Cancelled request ID cannot reopen expired Checkout');
$session['status']='open'; $race=true;
ok($service->read('alice', ['orderId'=>$id, 'cancel'=>true])['state'] === 'success', 'Payment completed during cancellation wins');
ok($service->read('alice', ['sessionId'=>'cs_test_one'])['state'] === 'success', 'Legacy session-only return is verified');
$session['status']='complete'; $record['purchase']=['offer'=>'subscription','expiresAt'=>time()+3600,'revoked'=>false];
$ledger->grants=['subscriptionExpiresAt'=>$record['purchase']['expiresAt']];
ok($service->read('alice', $input)['state'] === 'success', 'Subscription saved through paid period');
ok($service->read('alice', $input)['expiresAt'] === $record['purchase']['expiresAt'], 'Return exposes actual verified paid-through time, never a guessed month');
$record['purchase']=['offer'=>'permanent','revoked'=>false]; $ledger->grants=['permanent'=>true];
ok($service->read('alice', $input)['state'] === 'success', 'Permanent access saved');
echo "PASS: $checks checkout return checks; no network calls.\n";
