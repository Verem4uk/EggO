<?php
declare(strict_types=1);
require __DIR__.'/fulfillment.php';
use EggO\Payments\{StripePurchases, AccessGrants};
function liveFixture(array $value): array {
    foreach($value as $key=>&$item){
        if($key==='livemode')$item=true;
        elseif($key==='environment'&&$item==='sandbox')$item='live';
        elseif(is_array($item))$item=liveFixture($item);
    }
    return $value;
}
$reader=new StripePurchases('sk_live_fixture','eggo-dfbed',$files,'live');
$bound=['uid'=>'alice','offer'=>'level_24h','level'=>4,'priceId'=>'price_level','parameters'=>['customer'=>'cus_alice'],
    'amountMinor'=>500,'baseAmountMinor'=>1000];
$files->write('checkout-'.$orderId,$bound);
$session=liveFixture($session);$session['id']='cs_live_one';$session['amount_total']=500;$session['payment_intent']['latest_charge']['amount']=500;
$http->responses['/v1/checkout/sessions/cs_live_one']=$session;
$liveTarget=['kind'=>'checkout','id'=>'cs_live_one'];
$paid=$reader->snapshot($liveTarget);
expect($paid['purchase']['environment']==='live'&&!$paid['purchase']['revoked'],'Live day pass not fulfilled');
expect(AccessGrants::aggregate([$paid['purchase']],'live')['levelExpiresAt'][4]>time(),'Live day grant not available');
expect(AccessGrants::aggregate([$paid['purchase']],'sandbox')['levelExpiresAt'][4]===0,'Live payment leaked to sandbox');
$http->responses['/v1/checkout/sessions/cs_live_one']['livemode']=false;
denied(fn()=>$reader->snapshot($liveTarget),'invalid_order_binding');
foreach(['subscription'=>5000,'annual'=>50000]as$offer=>$base){
    $files->write('checkout-'.$orderId,[...$bound,'offer'=>$offer,'level'=>null,'priceId'=>'price_month','amountMinor'=>intdiv($base,2),'baseAmountMinor'=>$base]);
    $sub=liveFixture($sub);$sub['metadata']['offer']=$offer;
    $http->responses['/v1/subscriptions/sub_one']=$sub;
    $invoice=liveFixture($invoice);$invoice['billing_reason']='subscription_create';$invoice['amount_paid']=intdiv($base,2);
    $http->responses['/v1/invoices']=$list([$invoice]);
    $http->responses['/v1/invoice_payments']['data'][0]['amount_paid']=intdiv($base,2);
    $http->responses['/v1/payment_intents/pi_month']=liveFixture($http->responses['/v1/payment_intents/pi_month']);
    $http->responses['/v1/payment_intents/pi_month']['latest_charge']['amount']=intdiv($base,2);
    $initial=$reader->snapshot($subTarget);
    expect($initial['purchase']['environment']==='live'&&$initial['purchase']['expiresAt']===$periodEnd,'Live discounted subscription not granted');
    $http->responses['/v1/invoices']['data'][0]['billing_reason']='subscription_cycle';
    expect($reader->snapshot($subTarget)['purchase']['expiresAt']===0,'Live renewal retained welcome discount');
    $http->responses['/v1/invoices']['data'][0]['amount_paid']=$base;
    $http->responses['/v1/invoice_payments']['data'][0]['amount_paid']=$base;
    $http->responses['/v1/payment_intents/pi_month']['latest_charge']['amount']=$base;
    expect($reader->snapshot($subTarget)['purchase']['expiresAt']===$periodEnd,'Live renewal failed');
}
echo "PASS: live-mode charge/invoice fulfillment, discounted first period, full-price renewals and isolated access. No network calls.\n";
