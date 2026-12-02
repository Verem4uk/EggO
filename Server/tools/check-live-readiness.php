<?php
declare(strict_types=1);
// Read-only live checks. No Checkout, customer, charge or subscription is created.
require __DIR__.'/../private/vendor/autoload.php';
use EggO\Payments\{PaymentEnvironment, StripeApi, Checkout, JsonFiles};
try {
    $config = require __DIR__.'/../private/config.live.php';
    PaymentEnvironment::key($config['stripeSecretKey'], 'live');
    $api = new \Stripe\StripeClient($config['stripeSecretKey']);
    $account = null; $accountCheck = 'verified';
    try { $account = $api->accounts->retrieve(); }
    catch (\Stripe\Exception\PermissionException) { $accountCheck = 'account_read_permission_missing'; }
    $catalogue = json_decode(file_get_contents(__DIR__.'/../../Firebase/stripe-products.live.json'),true,32,JSON_THROW_ON_ERROR);
    $checkout = new Checkout($catalogue,$config,new StripeApi($config['stripeSecretKey'],'live'),new JsonFiles(__DIR__.'/../.tools/live-readiness'));
    $validate = new ReflectionMethod($checkout,'validatedPrice');
    $offers=[];
    foreach($catalogue['offers'] as $name=>$offer){
        try {$offers[$name]=['verified'=>true,'priceId'=>$validate->invoke($checkout,$offer)];}
        catch(\EggO\Payments\Problem $e){
            $offers[$name]=['verified'=>false,'reason'=>$e->reason];
            $product=$api->products->retrieve($offer['productId'],['expand'=>['default_price']]);$p=$product->default_price;
            $offers[$name]['actual']=['name'=>$product->name,'active'=>$product->active,'livemode'=>$product->livemode,
                'amountMinor'=>$p->unit_amount??null,'currency'=>$p->currency??null,'interval'=>$p->recurring->interval??null];
        }
        catch(\Stripe\Exception\PermissionException){$offers[$name]=['verified'=>false,'reason'=>'product_read_permission_missing'];}
    }
    echo json_encode(['environment'=>'live','accountCheck'=>$accountCheck,'chargesEnabled'=>$account?->charges_enabled,'payoutsEnabled'=>$account?->payouts_enabled,
        'requirementsDue'=>$account?->requirements?->currently_due ?? [],'offers'=>$offers,'remoteWrites'=>0],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}catch(\EggO\Payments\Problem $e){fwrite(STDERR,'Live readiness: '.$e->reason."\n");exit(1);}
catch(Throwable $e){fwrite(STDERR,'Live readiness failed ('.get_class($e).").\n");exit(1);}
