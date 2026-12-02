<?php
declare(strict_types=1);
require __DIR__.'/../private/vendor/autoload.php';
try{
    $config=require __DIR__.'/../private/config.live.php';
    \EggO\Payments\PaymentEnvironment::key($config['stripeSecretKey'],'live');
    $api=new \Stripe\StripeClient($config['stripeSecretKey']);
    $checks=[
        'account'=>fn()=>$api->accounts->retrieve(),
        'webhooks'=>fn()=>$api->webhookEndpoints->all(['limit'=>1]),
        'coupons'=>fn()=>$api->coupons->all(['limit'=>1]),
        'portal_configuration'=>fn()=>$api->billingPortal->configurations->all(['limit'=>1]),
        'invoices'=>fn()=>$api->invoices->all(['limit'=>1]),
        'invoice_payments'=>fn()=>$api->invoicePayments->all(['limit'=>1]),
        'subscriptions'=>fn()=>$api->subscriptions->all(['limit'=>1]),
        'checkout_sessions'=>fn()=>$api->checkout->sessions->all(['limit'=>1]),
        'disputes'=>fn()=>$api->disputes->all(['limit'=>1]),
        'refunds'=>fn()=>$api->refunds->all(['limit'=>1]),
    ];
    $results=[];
    foreach($checks as $name=>$check){
        try{$check();$results[$name]=['read'=>true];}
        catch(\Stripe\Exception\PermissionException $e){
            preg_match_all('/rak_[a-zA-Z0-9_]+/',$e->getMessage(),$matches);
            $safe=preg_replace('/\b(?:rk|sk|pk)_(?:live|test)_[^\s\x27\x22]+/', '[redacted-key]', $e->getMessage());
            if(str_contains($safe,$config['stripeSecretKey']))throw new RuntimeException('Secret redaction guard');
            $results[$name]=['read'=>false,'missingPermissions'=>array_values(array_unique($matches[0])), 'explanation'=>$safe];
        }
    }
    echo json_encode(['checks'=>$results,'remoteWrites'=>0],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,'Permission check failed ('.get_class($e).").\n");exit(1);}
