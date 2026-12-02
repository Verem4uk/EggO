<?php
declare(strict_types=1);
require __DIR__.'/run.php';
use EggO\Payments\{PaymentEnvironment, AccessGrants, Webhook, JsonFiles, Checkout};
PaymentEnvironment::key('sk_live_fixture','live');
rejects(fn()=>PaymentEnvironment::key('sk_test_fixture','live'),'live_key_required',503);
rejects(fn()=>PaymentEnvironment::key('sk_live_fixture','sandbox'),'sandbox_key_required',503);
rejects(fn()=>PaymentEnvironment::check('production-ish'),'invalid_environment',503);
check(PaymentEnvironment::users('live')==='eggoUsers'&&PaymentEnvironment::events('live')==='eggoEvents','Wrong live namespaces');
$liveCatalogue=[...$catalogue,'environment'=>'live'];$liveConfig=[...$config,'environment'=>'live'];
foreach(['level_24h'=>500,'subscription'=>2500,'annual'=>25000]as$offer=>$amount){
    $stripe=new FakeStripe($liveCatalogue);$files=new JsonFiles($root.'/live-'.$offer);
    $checkout=new Checkout($liveCatalogue,$liveConfig,$stripe,$files,null,fn()=>['eligible'=>true],fn()=>'welcome');
    $input=input($offer,$offer==='level_24h'?3:null);$input['expectedAmountMinor']=$amount;$input['environment']='live';
    $response=$checkout->create('alice',$input);$parameters=$stripe->sessions[0]['parameters'];
    check($response['environment']==='live'&&str_starts_with($response['checkoutSessionId'],'cs_live_'),'Live response uses sandbox');
    check($parameters['metadata']['environment']==='live','Live order mislabeled');
    check($parameters['discounts'][0]['coupon']==='welcome','Live discount missing');
    check($parameters['mode']===($offer==='level_24h'?'payment':'subscription'),'Live subscription mode lost');
    rejects(fn()=>$checkout->create('alice',[...$input,'environment'=>'sandbox']),'environment_mismatch',409);
    $stale=$input;unset($stale['environment']);
    rejects(fn()=>$checkout->create('alice',$stale),'environment_mismatch',409);
    $stripe->alterProduct=fn($p)=>[...$p,'livemode'=>false];
    rejects(fn()=>$checkout->create('bob',$input),'catalogue_mismatch',503);
}
rejects(fn()=>new Checkout($catalogue,$liveConfig,new FakeStripe($catalogue),new JsonFiles($root.'/wrong')),'live_catalogue_required',503);
$grants=[['offer'=>'annual','environment'=>'sandbox','revoked'=>false,'expiresAt'=>time()+1000]];
check(AccessGrants::aggregate($grants,'live')['subscriptionExpiresAt']===0,'Sandbox purchase granted live access');
$grants[0]['environment']='live';
check(AccessGrants::aggregate($grants,'sandbox')['subscriptionExpiresAt']===0,'Live purchase granted sandbox access');
$body=json_encode(['id'=>'evt_live_fixture','object'=>'event','livemode'=>true,'type'=>'invoice.paid','data'=>['object'=>['id'=>'in_one']]]);
$secret='whsec_fixture';$stamp=time();$signature='t='.$stamp.',v1='.hash_hmac('sha256',$stamp.'.'.$body,$secret);
check(Webhook::verify($body,$signature,$secret,'live')['livemode']===true,'Valid live event rejected');
rejects(fn()=>Webhook::verify($body,$signature,$secret,'sandbox'),'sandbox_event_required',400);
$body=str_replace('"livemode":true','"livemode":false',$body);$signature='t='.$stamp.',v1='.hash_hmac('sha256',$stamp.'.'.$body,$secret);
rejects(fn()=>Webhook::verify($body,$signature,$secret,'live'),'live_event_required',400);
echo "PASS: explicit key/object modes, three live offer prices, namespace isolation and signed live webhook boundaries. No network calls.\n";
