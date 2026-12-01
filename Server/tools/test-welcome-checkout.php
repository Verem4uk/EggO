<?php
declare(strict_types=1);
// Test-only Checkout sessions; deliberately separate project tag, no card charges.
require __DIR__.'/../private/vendor/autoload.php';
use EggO\Payments\{Checkout, JsonFiles, StripeApi, WelcomeOffer};
$api = null; $customers = []; $sessions = []; $failed = false;
try {
    $config = require __DIR__.'/../private/config.php';
    if (!str_starts_with($config['stripeSecretKey'],'sk_test_')) throw new RuntimeException('Sandbox required');
    $config['firebaseProjectId']='eggo-integration';
    $api = new \Stripe\StripeClient($config['stripeSecretKey']);
    $gateway = new StripeApi($config['stripeSecretKey']);
    $catalogue = json_decode(file_get_contents(__DIR__.'/../../Firebase/stripe-products.sandbox.json'),true,32,JSON_THROW_ON_ERROR);
    $run=bin2hex(random_bytes(8));
    foreach (['level_24h'=>500,'subscription'=>2500,'annual'=>25000] as $offer=>$amount) {
        $files=new JsonFiles(__DIR__.'/../.tools/welcome-checkout-'.$run.'-'.$offer);
        $welcome=new WelcomeOffer(fn()=>time()-86400,fn()=>false);
        $checkout=new Checkout($catalogue,$config,$gateway,$files,null,$welcome->quote(...),fn()=>'eggo-welcome-50-once-v1');
        $uid='eggo-welcome-fixture-'.$run;
        $result=$checkout->create($uid,['offer'=>$offer,'level'=>$offer==='level_24h'?3:null,'locale'=>'en','requestId'=>bin2hex(random_bytes(16)),'expectedAmountMinor'=>$amount]);
        $sessions[]=$result['checkoutSessionId'];
        $session=$api->checkout->sessions->retrieve($result['checkoutSessionId']);
        $customers[]=$session->customer;
        if ($session->livemode || $session->amount_total!==$amount || $session->amount_subtotal!==$amount*2 ||
            $session->mode!==($offer==='level_24h'?'payment':'subscription')) throw new RuntimeException('Checkout price mismatch');
        echo "PASS: sandbox Checkout $offer, $amount minor PLN, correct mode and 50% discount.\n";
    }
} catch (Throwable $e) {$failed=true;fwrite(STDERR,'Welcome Checkout test failed ('.get_class($e).").\n");}
finally {
    if ($api) {
        foreach ($sessions as $id) {try {$api->checkout->sessions->expire($id);} catch (Throwable) {$failed=true;}}
        foreach (array_unique($customers) as $id) {try {$api->customers->delete($id);} catch (Throwable) {$failed=true;}}
    }
    echo "Temporary Checkout sessions expired; temporary Stripe customers removed. No payments made.\n";
}
exit($failed?1:0);
