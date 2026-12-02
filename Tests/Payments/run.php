<?php
declare(strict_types=1);

require __DIR__ . '/../../Server/private/vendor/autoload.php';

use EggO\Payments\Checkout;
use EggO\Payments\CheckoutRequest;
use EggO\Payments\FirebaseTokens;
use EggO\Payments\JsonFiles;
use EggO\Payments\Problem;
use EggO\Payments\StripeApi;
use EggO\Payments\StripeGateway;
use Firebase\JWT\JWT;

$checks = 0;
function check(bool $condition, string $description): void {
    global $checks;
    $checks++;
    if (!$condition) { throw new RuntimeException($description); }
}
function rejects(callable $action, string $reason, int $status): void {
    try { $action(); }
    catch (Problem $problem) {
        check($problem->reason === $reason && $problem->status === $status, 'Unexpected rejection: ' . $problem->reason);
        return;
    }
    throw new RuntimeException('Did not reject: ' . $reason);
}

final class FakeStripe implements StripeGateway {
    public array $sessions = [];
    public array $customers = [];
    public ?Closure $alterProduct = null;
    public bool $loseNextResponse = false;
    public function __construct(private array $catalogue) {}
    public function product(string $id): array {
        $offers = array_values(array_filter($this->catalogue['offers'], fn($offer) => $offer['productId'] === $id));
        $expected = $offers[0];
        $recurring = $expected['checkoutMode'] === 'subscription';
        $live = $this->catalogue['environment'] === 'live';
        $product = ['id' => $id, 'active' => true, 'livemode' => $live, 'default_price' => [
            'id' => 'price_test_' . $id, 'product' => $id, 'active' => true, 'livemode' => $live,
            'currency' => 'pln', 'unit_amount' => $expected['amountMinor'], 'billing_scheme' => 'per_unit',
            'type' => $recurring ? 'recurring' : 'one_time',
            'recurring' => $recurring ? ['interval' => $expected['recurringInterval'], 'interval_count' => 1, 'usage_type' => 'licensed'] : null,
        ]];
        return $this->alterProduct ? ($this->alterProduct)($product) : $product;
    }
    public function createCustomer(string $uid, string $project, string $idempotencyKey): string {
        $this->customers[] = compact('uid', 'project', 'idempotencyKey');
        return 'cus_test_' . count($this->customers);
    }
    public function createSession(array $parameters, string $idempotencyKey): array {
        $this->sessions[] = compact('parameters', 'idempotencyKey');
        if ($this->loseNextResponse) { $this->loseNextResponse = false; throw new RuntimeException('Simulated lost response'); }
        $live = $this->catalogue['environment'] === 'live';
        return ['id' => ($live ? 'cs_live_' : 'cs_test_') . count($this->sessions), 'livemode' => $live,
            'url' => 'https://checkout.stripe.com/c/pay/test', 'expires_at' => $parameters['expires_at']];
    }
}

$root = dirname(__DIR__, 2) . '/Server/.tools/payment-tests-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);
$catalogue = json_decode(file_get_contents(__DIR__ . '/../../Firebase/stripe-products.sandbox.json'), true, 32, JSON_THROW_ON_ERROR);
$config = ['firebaseProjectId' => 'eggo-dfbed', 'successUrl' => 'https://verlema.life/EggO/api/checkout-return.html?session_id={CHECKOUT_SESSION_ID}',
    'cancelUrl' => 'https://verlema.life/EggO/api/checkout-return.html?result=cancelled'];
function fixture(): array {
    global $root, $catalogue, $config;
    $files = new JsonFiles($root . '/' . bin2hex(random_bytes(8)));
    $stripe = new FakeStripe($catalogue);
    return [new Checkout($catalogue, $config, $stripe, $files), $stripe, $files];
}
function input(string $offer = 'level_24h', ?int $level = 3): array {
    return ['offer' => $offer, 'level' => $level, 'requestId' => bin2hex(random_bytes(16)), 'locale' => 'ru'];
}

try {
    foreach (['level_24h' => 3, 'subscription' => null, 'annual' => null] as $offer => $level) {
        [$checkout, $stripe] = fixture();
        $request = input($offer, $level);
        $response = $checkout->create('alice', $request);
        $parameters = $stripe->sessions[0]['parameters'];
        check($response['environment'] === 'sandbox', 'Wrong environment');
        check($parameters['client_reference_id'] === 'alice', 'Wrong account binding');
        check($parameters['metadata']['firebase_uid'] === 'alice', 'Missing owner metadata');
        check($parameters['metadata']['firebase_project'] === 'eggo-dfbed', 'Missing project');
        check($parameters['metadata']['offer'] === $offer, 'Wrong offer');
        foreach (['success_url', 'cancel_url'] as $returnKey) {
            parse_str(parse_url($parameters[$returnKey], PHP_URL_QUERY), $returnQuery);
            check(($returnQuery['eggo_order'] ?? '') === $parameters['metadata']['order_id'] &&
                ($returnQuery['eggo_lang'] ?? '') === 'ru', 'Return lost its order or game language');
        }
        check($parameters['line_items'][0]['quantity'] === 1, 'Wrong quantity');
        check(($parameters['allowed_payment_method_types'] ?? []) === ['card'] && !isset($parameters['payment_method_types']),
            'Use the current Stripe API payment-method parameter');
        check($parameters['mode'] === ($offer !== 'level_24h' ? 'subscription' : 'payment'), 'Wrong Checkout mode');
        $nested = $offer !== 'level_24h' ? 'subscription_data' : 'payment_intent_data';
        check($parameters[$nested]['metadata'] === $parameters['metadata'], 'Payment lifecycle lost identity');
        if ($level !== null) {
            check($parameters['metadata']['level'] === '3', 'Wrong selected level');
            check($parameters['metadata']['access_duration_hours'] === '24', 'Wrong pass length');
        }
        check(!isset($parameters['metadata']['paidAt']), 'Creating Checkout falsely records payment');
        check($checkout->create('alice', $request) === $response && count($stripe->sessions) === 1, 'Duplicate request created another payment');
    }

    foreach ([null, 0, 1, 2, 8, '3', 3.0] as $level) {
        [$checkout] = fixture();
        $request = input(); $request['level'] = $level;
        rejects(fn() => $checkout->create('alice', $request), 'invalid_level', 422);
    }
    foreach (['uid', 'amount', 'priceId', 'successUrl'] as $field) {
        [$checkout] = fixture(); $request = input(); $request[$field] = 'attacker';
        rejects(fn() => $checkout->create('alice', $request), 'unknown_fields', 422);
    }
    [$checkout, $stripe] = fixture(); $request = input();
    $checkout->create('alice', $request); $request['level'] = 4;
    rejects(fn() => $checkout->create('alice', $request), 'request_id_reused', 409);
    $checkout->create('bob', $request);
    check(count($stripe->customers) === 2 && $stripe->sessions[1]['parameters']['client_reference_id'] === 'bob', 'Accounts share customer/order');
    $next = input(); $checkout->create('alice', $next);
    check(count($stripe->customers) === 2, 'Repeated purchase creates another Stripe customer');
    rejects(fn() => $checkout->create('alice', input('subscription', 3)), 'unexpected_level', 422);
    $bad = input(); $bad['locale'] = 'javascript:alert(1)';
    rejects(fn() => $checkout->create('alice', $bad), 'invalid_locale', 422);
    $bad = input(); $bad['requestId'] = '../escape';
    rejects(fn() => $checkout->create('alice', $bad), 'invalid_request_id', 422);

    // Lost network responses must retry byte-equivalent Stripe parameters.
    [$checkout, $stripe] = fixture(); $request = input(); $stripe->loseNextResponse = true;
    try { $checkout->create('alice', $request); } catch (RuntimeException) {}
    $checkout->create('alice', $request);
    check($stripe->sessions[0] === $stripe->sessions[1], 'Retry changed Stripe idempotency parameters');

    $mutations = [
        fn($p) => array_replace($p, ['livemode' => true]),
        fn($p) => array_replace($p, ['active' => false]),
        fn($p) => array_replace($p, ['default_price' => null]),
        fn($p) => array_replace($p, ['default_price' => array_replace($p['default_price'], ['unit_amount' => 2000])]),
        fn($p) => array_replace($p, ['default_price' => array_replace($p['default_price'], ['currency' => 'eur'])]),
        fn($p) => array_replace($p, ['default_price' => array_replace($p['default_price'], ['livemode' => true])]),
        fn($p) => array_replace($p, ['default_price' => array_replace($p['default_price'], ['product' => 'prod_wrong'])]),
        fn($p) => array_replace($p, ['default_price' => array_replace($p['default_price'], ['billing_scheme' => 'tiered'])]),
        fn($p) => array_replace($p, ['default_price' => array_replace($p['default_price'], ['recurring' => ['interval' => 'year']])]),
    ];
    foreach ($mutations as $mutation) {
        [$checkout, $stripe] = fixture(); $stripe->alterProduct = $mutation;
        rejects(fn() => $checkout->create('alice', input()), 'catalogue_mismatch', 503);
        check(count($stripe->sessions) === 0, 'Invalid catalogue created a payment');
    }
    [$checkout, $stripe] = fixture();
    $stripe->alterProduct = fn($p) => array_replace($p, ['default_price' => array_replace($p['default_price'], ['recurring' => ['interval' => 'year', 'interval_count' => 1, 'usage_type' => 'licensed']])]);
    rejects(fn() => $checkout->create('alice', input('subscription', null)), 'catalogue_mismatch', 503);
    rejects(fn() => new StripeApi('sk_live_notallowed'), 'sandbox_key_required', 503);

    // Real RSA signing and the installed Firebase JWT verifier; no network.
    $opensslConfig = $root . '/openssl.cnf';
    file_put_contents($opensslConfig, "[req]\ndistinguished_name=req_dn\n[req_dn]\n");
    $rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $opensslConfig]);
    check($rsa !== false, 'Could not generate test RSA key');
    openssl_pkey_export($rsa, $privateKey, null, ['config' => $opensslConfig]);
    $publicKey = openssl_pkey_get_details($rsa)['key'];
    $identity = new FirebaseTokens('eggo-dfbed', fn($kid) => ['test-key' => $publicKey]);
    $claims = ['aud' => 'eggo-dfbed', 'iss' => 'https://securetoken.google.com/eggo-dfbed',
        'sub' => 'alice', 'iat' => time() - 60, 'auth_time' => time() - 120, 'exp' => time() + 600];
    $sign = fn($value) => JWT::encode($value, $privateKey, 'RS256', 'test-key');
    check($identity->verify($sign($claims)) === 'alice', 'Valid identity rejected');
    foreach ([['aud' => 'another-project'], ['iss' => 'https://attacker.example'], ['sub' => ''],
        ['exp' => time() - 1], ['iat' => time() + 600], ['auth_time' => time() + 600], ['exp' => null], ['iat' => null], ['auth_time' => null]] as $changes) {
        rejects(fn() => $identity->verify($sign(array_replace($claims, $changes))), 'invalid_identity', 401);
    }
    $tampered = explode('.', $sign($claims));
    $tampered[1] = JWT::urlsafeB64Encode(json_encode(array_replace($claims, ['sub' => 'bob'])));
    rejects(fn() => $identity->verify(implode('.', $tampered)), 'invalid_identity', 401);
    rejects(fn() => $identity->verify(JWT::encode($claims, str_repeat('x', 32), 'HS256', 'test-key')), 'invalid_identity', 401);
    rejects(fn() => $identity->verify(JWT::encode($claims, $privateKey, 'RS256', 'unknown-key')), 'invalid_identity', 401);

    $server = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json; charset=utf-8',
        'HTTP_AUTHORIZATION' => 'Bearer signed-token', 'HTTP_ORIGIN' => 'https://verlema.life'];
    check(CheckoutRequest::origin($server, ['https://verlema.life']) === 'https://verlema.life', 'Valid origin rejected');
    rejects(fn() => CheckoutRequest::origin(array_replace($server, ['HTTP_ORIGIN' => 'https://attacker.example']), ['https://verlema.life']), 'origin_not_allowed', 403);
    check(CheckoutRequest::parse($server, json_encode(input()))['token'] === 'signed-token', 'Bearer token not forwarded');
    rejects(fn() => CheckoutRequest::parse(array_replace($server, ['REQUEST_METHOD' => 'GET']), '{}'), 'method_not_allowed', 405);
    rejects(fn() => CheckoutRequest::parse(array_replace($server, ['CONTENT_TYPE' => 'text/plain']), '{}'), 'json_required', 415);
    rejects(fn() => CheckoutRequest::parse(array_replace($server, ['HTTP_AUTHORIZATION' => '']), '{}'), 'sign_in_required', 401);
    rejects(fn() => CheckoutRequest::parse($server, str_repeat('x', 4097)), 'request_too_large', 413);
    rejects(fn() => CheckoutRequest::parse($server, '[]'), 'json_object_required', 400);
    rejects(fn() => CheckoutRequest::parse($server, '{broken'), 'invalid_json', 400);
    $files = new JsonFiles($root . '/limits');
    $files->limit('alice', 2, 60); $files->limit('alice', 2, 60);
    rejects(fn() => $files->limit('alice', 2, 60), 'rate_limited', 429);
    $files->limit('bob', 2, 60);
    rejects(fn() => $files->locked('same', fn() => $files->locked('same', fn() => null)), 'request_in_progress', 409);
    echo "PASS: $checks PHP payment checks; authenticated identity, catalogue validation, ownership, idempotency and HTTP boundaries. No external payments.\n";
} finally {
    // Only remove the unique directory created by this run, inside .tools.
    $expectedParent = realpath(__DIR__ . '/../../Server/.tools');
    $resolved = realpath($root);
    if ($resolved && $expectedParent && dirname($resolved) === $expectedParent && str_starts_with(basename($resolved), 'payment-tests-')) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($resolved);
    }
}
