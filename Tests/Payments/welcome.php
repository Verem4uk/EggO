<?php
declare(strict_types=1);
require __DIR__ . '/run.php';
use EggO\Payments\{WelcomeOffer, Checkout, AccessGrants};
$now = 1800000000; $created = $now - 86400; $paid = false;
$welcome = new WelcomeOffer(function () use (&$created) {return $created;}, function () use (&$paid) {return $paid;}, fn()=>$now);
check($welcome->quote('alice')['percentOff'] === 50, 'New account has no welcome offer');
$paid = true; check(!$welcome->quote('alice')['eligible'], 'Paid account reused the offer');
$paid = false; $created = $now - 7*86400; check(!$welcome->quote('alice')['eligible'], 'Offer available at deadline');
$created++; check($welcome->quote('alice')['eligible'], 'Offer ended before seven days');
$created = $now + 61; rejects(fn()=>$welcome->quote('alice'), 'registration_date_unavailable', 503);
$created = $now - 86400;
foreach (['level_24h'=>500, 'subscription'=>2500, 'annual'=>25000] as $offer=>$amount) {
    [$unused, $stripe, $files] = fixture();
    $checkout = new Checkout($catalogue, $config, $stripe, $files, null, $welcome->quote(...), fn()=>'eggo-welcome-50-once-v1');
    $input = input($offer, $offer === 'level_24h' ? 3 : null); $input['expectedAmountMinor'] = $amount;
    $response = $checkout->create('alice', $input);
    $parameters = $stripe->sessions[0]['parameters'];
    check($parameters['discounts'][0]['coupon'] === 'eggo-welcome-50-once-v1', 'Missing server discount');
    check(!isset($parameters['allow_promotion_codes']), 'Promo code field enabled');
    $record = $files->read('checkout-'. $parameters['metadata']['order_id']);
    check($record['amountMinor'] === $amount && $record['baseAmountMinor'] === $amount*2, 'Incorrect expected charge');
    $paid = true;
    check($checkout->create('alice', $input) === $response, 'Retry changed reserved discount');
    $input['requestId'] = bin2hex(random_bytes(16));
    rejects(fn()=>$checkout->create('alice', $input), 'offer_changed', 409);
    $paid = false;
}
$grants = AccessGrants::aggregate([['offer'=>'annual','environment'=>'sandbox','revoked'=>false,'expiresAt'=>$now+365*86400]]);
check(!$grants['permanent'] && $grants['subscriptionExpiresAt'] === $now+365*86400, 'Annual access became permanent');
echo "PASS: welcome eligibility, exact seven-day deadline, one-purchase consumption, retry stability, all three discounted prices and annual expiry.\n";
