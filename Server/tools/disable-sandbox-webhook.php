<?php
declare(strict_types=1);
require __DIR__.'/../private/vendor/autoload.php';
try{
    $config=require __DIR__.'/../private/config.php';
    \EggO\Payments\PaymentEnvironment::key($config['stripeSecretKey'],'sandbox');
    $api=new \Stripe\StripeClient($config['stripeSecretKey']);
    $id=$config['stripeWebhookEndpointId']??'';
    if(!$id)throw new RuntimeException('Saved sandbox webhook ID required');
    $endpoint=$api->webhookEndpoints->retrieve($id);
    if($endpoint->url!=='https://verlema.life/EggO/api/webhook.php'||$endpoint->livemode!==false)throw new RuntimeException('Sandbox webhook binding mismatch');
    $api->webhookEndpoints->update($id,['disabled'=>true]);
    echo "PASS: former sandbox webhook disabled. Sandbox records retained; live endpoint unchanged.\n";
}catch(Throwable $e){fwrite(STDERR,'Sandbox webhook disable failed ('.get_class($e).").\n");exit(1);}
