<?php
declare(strict_types=1);
// Prepares live configuration, but performs NO charge/Checkout/subscription.
require __DIR__.'/../private/vendor/autoload.php';
use EggO\Payments\{PaymentEnvironment, StripeApi, Checkout, JsonFiles, Billing, PaymentLedger, AccessGrants, Webhook};
try {
    $path=__DIR__.'/../private/config.live.php';$config=require $path;
    PaymentEnvironment::key($config['stripeSecretKey'],'live');
    $api=new \Stripe\StripeClient($config['stripeSecretKey']);
    $account=$api->accounts->retrieve();
    if (!$account->charges_enabled || !$account->payouts_enabled) throw new RuntimeException('Live account is not ready for charges and payouts; complete the Stripe account task first');
    $catalogue=json_decode(file_get_contents(__DIR__.'/../../Firebase/stripe-products.live.json'),true,32,JSON_THROW_ON_ERROR);
    $files=new JsonFiles(__DIR__.'/../.tools/live-readiness');
    $checkout=new Checkout($catalogue,$config,new StripeApi($config['stripeSecretKey'],'live'),$files);
    $validate=new ReflectionMethod($checkout,'validatedPrice');
    foreach($catalogue['offers']as$offer)$validate->invoke($checkout,$offer);
    $emptyLedger=new class implements PaymentLedger {
        public function access(string $uid):array{return AccessGrants::aggregate([],'live');}
        public function apply(string $e,string $u,string $p,array $v):void{throw new RuntimeException('Read-only ledger');}
    };
    (new Billing($config,$files,$emptyLedger))->welcomeCoupon();
    $url='https://verlema.life/EggO/api/webhook.php';
    if(!empty($config['stripeWebhookEndpointId'])) {
        $endpoint=$api->webhookEndpoints->retrieve($config['stripeWebhookEndpointId']);
        if($endpoint->url!==$url || !$endpoint->livemode || empty($config['stripeWebhookSecret']))throw new RuntimeException('Live webhook binding or secret mismatch');
        $endpoint=$api->webhookEndpoints->update($endpoint->id,['enabled_events'=>Webhook::EVENTS,'disabled'=>false]);
    } else {
        foreach($api->webhookEndpoints->all(['limit'=>100])->autoPagingIterator()as$existing){
            if($existing->url===$url)throw new RuntimeException('Existing live webhook needs its signing secret in config.live.php and stripeWebhookEndpointId');
        }
        $endpoint=$api->webhookEndpoints->create(['url'=>$url,'enabled_events'=>Webhook::EVENTS,
            'api_version'=>\Stripe\Stripe::getApiVersion(),'description'=>'EggO live purchases and subscription access',
            'metadata'=>['application'=>'eggo','environment'=>'live','firebase_project'=>$config['firebaseProjectId']]],
            ['idempotency_key'=>'eggo-live-webhook-v1']);
        if(!$endpoint->livemode || !str_starts_with($endpoint->secret??'','whsec_'))throw new RuntimeException('Invalid live webhook response');
        $config['stripeWebhookEndpointId']=$endpoint->id;$config['stripeWebhookSecret']=$endpoint->secret;
        if(file_put_contents($path,"<?php\ndeclare(strict_types=1);\nreturn ".var_export($config,true).";\n",LOCK_EX)===false)throw new RuntimeException('Cannot save live secret');
    }
    $directory=__DIR__.'/../private/var/deploy/live';if(!is_dir($directory))mkdir($directory,0700,true);
    $enable=in_array('--enable-checkout',$argv,true);
    $overrides=['environment'=>'live','checkoutEnabled'=>$enable,'webhookEnabled'=>true,
        'stripeSecretKey'=>$config['stripeSecretKey'],'stripeWebhookSecret'=>$config['stripeWebhookSecret']];
    $runtime="<?php\ndeclare(strict_types=1);\nreturn array_replace(require __DIR__ . '/config.example.php', ".var_export($overrides,true).
        ", ['cataloguePath'=>__DIR__.'/stripe-products.live.json', 'dataDirectory'=>__DIR__.'/var/live']);\n";
    file_put_contents($directory.'/config.php',$runtime,LOCK_EX);chmod($directory.'/config.php',0600);
    if(is_file(__DIR__.'/../private/analytics-config.php')) {
        $analytics=require __DIR__.'/../private/analytics-config.php';$analytics['environment']='live';
        if(!preg_match('/^G-[A-Z0-9]+$/D',$analytics['measurementId']??'') || !preg_match('/^[A-Za-z0-9_-]{8,128}$/D',$analytics['apiSecret']??''))
            throw new RuntimeException('Live analytics configuration is incomplete');
        $analytics['enabled']=true;
        file_put_contents($directory.'/analytics-config.php',"<?php\ndeclare(strict_types=1);\nreturn ".var_export($analytics,true).";\n",LOCK_EX);chmod($directory.'/analytics-config.php',0600);
    }
    echo "PASS: live account/catalogue/coupon/webhook verified; private runtime configuration prepared. Checkout ".($enable?'enabled':'disabled').". No charge created; nothing uploaded.\n";
}catch(\EggO\Payments\Problem $e){fwrite(STDERR,'Live preparation: '.$e->reason."\n");exit(1);}
catch(Throwable $e){fwrite(STDERR,'Live preparation failed ('.get_class($e)."): ".($e instanceof \Stripe\Exception\ApiErrorException ? 'Stripe request failed' : $e->getMessage())."\n");exit(1);}
