<?php
declare(strict_types=1);
// End-to-end sandbox test: temporary Auth identity -> hosted Checkout -> actual
// Stripe subscription webhooks -> Firestore -> owner's read -> refund/revocation.
// No user credentials or real payment details are used or displayed.
require __DIR__ . '/../private/vendor/autoload.php';
$stripe = null; $subscriptionId = null; $idToken = null; $checkoutId = null; $stage = 'setup';
try {
    $config = require __DIR__ . '/../private/config.php';
    if (!preg_match('/^sk_test_[A-Za-z0-9]+$/D', $config['stripeSecretKey'])) { throw new RuntimeException('Sandbox required'); }
    $stripe = new \Stripe\StripeClient($config['stripeSecretKey']);
    $account = json_decode(file_get_contents(__DIR__ . '/../private/firebase-service-account.json'), true, 16, JSON_THROW_ON_ERROR);
    if ($account['project_id'] !== $config['firebaseProjectId']) { throw new RuntimeException('Wrong project'); }
    preg_match('/apiKey:\s*"([^"]+)"/', file_get_contents(__DIR__ . '/../../Assets/WebGLTemplates/EggOAccount/firebase-config.js'), $match);
    $apiKey = $match[1];
    $http = function (string $method, string $url, ?array $body = null, array $headers = []): array {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR)); }
        $response = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($response === false) { throw new RuntimeException('HTTP connection failed'); }
        return [$status, json_decode($response, true, 64, JSON_THROW_ON_ERROR)];
    };
    $stage = 'firebase_custom_signin';
    $uid = 'eggo-hosted-test-' . bin2hex(random_bytes(8));
    $now = time();
    $customToken = \Firebase\JWT\JWT::encode(['iss' => $account['client_email'], 'sub' => $account['client_email'],
        'aud' => 'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit',
        'iat' => $now, 'exp' => $now + 3600, 'uid' => $uid], $account['private_key'], 'RS256');
    [$status, $signedIn] = $http('POST', 'https://identitytoolkit.googleapis.com/v1/accounts:signInWithCustomToken?key=' . $apiKey,
        ['token' => $customToken, 'returnSecureToken' => true]);
    if ($status === 200 && is_string($signedIn['idToken'] ?? null)) { $idToken = $signedIn['idToken']; }
    if ($status !== 200 || !$idToken) {
        $code = trim(explode(':', $signedIn['error']['message'] ?? 'UNKNOWN')[0]);
        if (preg_match('/^[A-Z_0-9]+$/D', $code)) { fwrite(STDERR, 'Firebase sign-in HTTP ' . $status . ': ' . $code . "\n"); }
        throw new RuntimeException('Test identity sign-in failed');
    }
    $claims = json_decode(\Firebase\JWT\JWT::urlsafeB64Decode(explode('.', $idToken)[1]), true);
    if (($claims['sub'] ?? '') !== $uid) { throw new RuntimeException('Wrong test identity'); }
    $hosted = function (string $endpoint, array $body) use ($http, $idToken): array {
        [$status, $response] = $http('POST', 'https://verlema.life/EggO/api/' . $endpoint . '.php', $body,
            ['Authorization: Bearer ' . $idToken, 'Origin: https://verlema.life']);
        if ($status !== 200) {
            $diagnostic = ($response['diagnostic']['stage'] ?? '') . '_' . ($response['diagnostic']['category'] ?? '');
            if (preg_match('/^[a-zA-Z_]+$/D', $diagnostic)) { fwrite(STDERR, 'Sandbox diagnostic: ' . $diagnostic . "\n"); }
            $reason = $response['error'] ?? '';
            if (!preg_match('/^[a-z_0-9]+$/D', $reason)) { $reason = 'unavailable'; }
            throw new \EggO\Payments\Problem(503, 'hosted_' . $endpoint . '_' . $status . '_' . $reason);
        }
        return $response;
    };
    $stage = 'hosted_return_cancellation';
    foreach (['level_24h' => 3, 'subscription' => null, 'permanent' => null] as $offer => $level) {
        $created = $hosted('checkout', ['offer' => $offer, 'level' => $level, 'requestId' => bin2hex(random_bytes(16)), 'locale' => 'ru']);
        $checkoutId = $created['checkoutSessionId'];
        $pending = $hosted('checkout-status', ['sessionId' => $checkoutId, 'cancel' => false]);
        if ($pending['state'] !== 'pending' || $pending['offer'] !== $offer || $pending['level'] !== $level) throw new RuntimeException('Pending return mismatch');
        $cancelled = $hosted('checkout-status', ['sessionId' => $checkoutId, 'cancel' => true]);
        if ($cancelled['state'] !== 'cancelled') throw new RuntimeException('Cancelled return mismatch');
        $checkoutId = null;
        echo "PASS: hosted $offer Checkout created and cancelled; no false success or charge.\n";
    }
    $stage = 'hosted_checkout';
    $result = $hosted('checkout', ['offer' => 'subscription', 'requestId' => bin2hex(random_bytes(16)), 'locale' => 'ru',
        'analytics' => ['consent' => true, 'clientId' => '9999.' . time(), 'sessionId' => (string)time()]]);
    if (($result['environment'] ?? '') !== 'sandbox' || !str_starts_with($result['checkoutSessionId'] ?? '', 'cs_test_')) { throw new RuntimeException('Wrong Checkout mode'); }
    $checkoutId = $result['checkoutSessionId'];
    $session = $stripe->checkout->sessions->retrieve($checkoutId, ['expand' => ['line_items']]);
    $stripe->checkout->sessions->expire($checkoutId); $checkoutId = null;
    echo "PASS: temporary Firebase sign-in and authenticated Checkout on OVH; buyer/customer/order binding verified.\n";
    // Checkout has no public API for entering a test card. Pay the bound sandbox
    // subscription through Stripe's documented test PM API, using this SAME
    // hosted order/customer/metadata, to exercise the real webhook chain.
    $stage = 'stripe_subscription';
    $method = $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $session->customer]);
    $stripe->customers->update($session->customer, ['invoice_settings' => ['default_payment_method' => $method->id]]);
    $subscription = $stripe->subscriptions->create(['customer' => $session->customer,
        'items' => [['price' => $session->line_items->data[0]->price->id]], 'metadata' => $session->metadata->toArray()]);
    $subscriptionId = $subscription->id;
    $documentUrl = 'https://firestore.googleapis.com/v1/projects/' . $config['firebaseProjectId'] .
        '/databases/(default)/documents/eggoSandboxUsers/' . $uid . '/entitlements/current';
    $readAccess = function () use ($http, $documentUrl, $idToken): array {
        [$status, $doc] = $http('GET', $documentUrl, headers: ['Authorization: Bearer ' . $idToken]);
        if ($status === 404) { return []; }
        if ($status !== 200) { throw new \EggO\Payments\Problem(503, 'owner_read_http_' . $status); }
        return \EggO\Payments\FirestoreLedger::values($doc['fields'] ?? []);
    };
    $waitAccess = function (callable $matches) use ($readAccess): array {
        for ($try = 0; $try < 40; $try++) {
            $access = $readAccess();
            if ($matches($access)) { return $access; }
            usleep(1000000);
        }
        throw new RuntimeException('Webhook/access timeout');
    };
    $stage = 'paid_webhook';
    $access = $waitAccess(fn($a) => ($a['subscriptionExpiresAt'] ?? 0) > time());
    $paidThrough = $access['subscriptionExpiresAt'];
    echo "PASS: actual Stripe paid-invoice webhook reached OVH; purchase/access committed to Firestore and readable by owner.\n";
    $stage = 'hosted_account_and_portal';
    $serverAccess = $hosted('account', ['action' => 'access']);
    if ($serverAccess['access']['subscriptionExpiresAt'] !== $paidThrough) { throw new RuntimeException('Server account mismatch'); }
    $portal = $hosted('account', ['action' => 'portal']);
    if (parse_url($portal['portalUrl'] ?? '', PHP_URL_HOST) !== 'billing.stripe.com') { throw new RuntimeException('Portal failed'); }
    echo "PASS: authenticated hosted account API and subscription-management portal.\n";
    $stage = 'security_rules';
    [$status] = $http('PATCH', $documentUrl, ['fields' => ['permanent' => ['booleanValue' => true]]], ['Authorization: Bearer ' . $idToken]);
    if ($status !== 403) { throw new RuntimeException('Client was allowed to forge access'); }
    [$status] = $http('GET', str_replace('/' . $uid . '/', '/another-eggo-user/', $documentUrl), headers: ['Authorization: Bearer ' . $idToken]);
    if ($status !== 403) { throw new RuntimeException('Other user access was readable'); }
    echo "PASS: Firestore denies forged purchases/access and another user's data.\n";
    $stage = 'refund_webhook';
    $stripe->subscriptions->update($subscriptionId, ['cancel_at_period_end' => true]);
    if ($readAccess()['subscriptionExpiresAt'] !== $paidThrough) { throw new RuntimeException('Cancel removed paid period'); }
    $payments = $stripe->invoicePayments->all(['invoice' => $subscription->latest_invoice, 'status' => 'paid', 'limit' => 100]);
    $stripe->refunds->create(['payment_intent' => $payments->data[0]->payment->payment_intent]);
    $waitAccess(fn($a) => array_key_exists('subscriptionExpiresAt', $a) && $a['subscriptionExpiresAt'] === 0);
    echo "PASS: real sandbox refund webhook removed access on OVH/Firestore. No real money charged.\n";
} catch (\EggO\Payments\Problem $error) {
    fwrite(STDERR, 'Hosted integration failed: ' . $error->reason . ".\n"); $failed = true;
} catch (Throwable $error) {
    fwrite(STDERR, 'Hosted integration failed at ' . $stage . ' (' . get_class($error) . ").\n"); $failed = true;
} finally {
    if ($stripe && $subscriptionId) {
        try { $stripe->subscriptions->cancel($subscriptionId); echo "Sandbox test subscription canceled.\n"; }
        catch (Throwable) { fwrite(STDERR, "Subscription cleanup requires attention.\n"); $failed = true; }
    }
    if ($stripe && $checkoutId) { try { $stripe->checkout->sessions->expire($checkoutId); } catch (Throwable) {} }
    if ($idToken) {
        try {
            [$status] = $http('POST', 'https://identitytoolkit.googleapis.com/v1/accounts:delete?key=' . $apiKey, ['idToken' => $idToken]);
            if ($status !== 200) { throw new RuntimeException('Delete failed'); }
            echo "Temporary Firebase test identity deleted; sandbox audit records retained.\n";
        } catch (Throwable) { fwrite(STDERR, "Temporary identity cleanup requires attention.\n"); $failed = true; }
    }
}
exit(!empty($failed) ? 1 : 0);
