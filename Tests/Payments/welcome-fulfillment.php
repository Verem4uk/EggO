<?php
declare(strict_types=1);
require __DIR__.'/fulfillment.php';
// Reuse the SDK HTTP boundary, with independent cases for each subscription period.
foreach (['subscription'=>5000,'annual'=>50000] as $offer=>$base) {
    $bound = $files->read('checkout-'.$orderId);
    $bound['offer']=$offer; $bound['baseAmountMinor']=$base; $bound['amountMinor']=intdiv($base,2);
    $bound['analytics']=['consent'=>true,'clientId'=>'123.456','sessionId'=>'123','capturedAt'=>time()];
    $files->write('checkout-'.$orderId,$bound);
    $sub['metadata']['offer']=$offer;
    $http->responses['/v1/subscriptions/sub_one']=$sub;
    $invoice['billing_reason']='subscription_create'; $invoice['amount_paid']=intdiv($base,2);
    $http->responses['/v1/invoices']=$list([$invoice]);
    $http->responses['/v1/invoice_payments']['data'][0]['amount_paid']=intdiv($base,2);
    $http->responses['/v1/payment_intents/pi_month']['latest_charge']['amount']=intdiv($base,2);
    $first=$reader->snapshot($subTarget);
    expect($first['purchase']['expiresAt']===$periodEnd,'Discounted subscription not granted');
    expect($first['transactions'][0]['amountMinor']===intdiv($base,2),'Discounted revenue inflated');
    $events=\EggO\Payments\AnalyticsEvents::build($first,'sandbox');
    expect(array_values($events)[0]['events'][0]['params']['value']===$base/200,'Analytics lost discounted revenue');
    $http->responses['/v1/invoices']['data'][0]['billing_reason']='subscription_cycle';
    expect($reader->snapshot($subTarget)['purchase']['expiresAt']===0,'Discount illegally accepted on renewal');
    $http->responses['/v1/invoices']['data'][0]['amount_paid']=$base;
    $http->responses['/v1/invoice_payments']['data'][0]['amount_paid']=$base;
    $http->responses['/v1/payment_intents/pi_month']['latest_charge']['amount']=$base;
    $renewal=$reader->snapshot($subTarget);
    expect($renewal['purchase']['expiresAt']===$periodEnd,'Full-price renewal not granted');
    expect($renewal['transactions'][0]['amountMinor']===$base,'Renewal revenue undercounted');
}
// One-day pass at 5 PLN: still grants only the selected level, for 24 hours.
$bound=$files->read('checkout-'.$orderId); $bound['offer']='level_24h'; $bound['level']=4;
$bound['priceId']='price_level'; $bound['baseAmountMinor']=1000; $bound['amountMinor']=500;
$files->write('checkout-'.$orderId,$bound);
$session['amount_total']=500; $session['payment_intent']['latest_charge']['amount']=500;
$http->responses['/v1/checkout/sessions/cs_test_one']=$session;
$day=$reader->snapshot($target);
expect($day['purchase']['expiresAt']===$paidAt+86400 && !$day['purchase']['revoked'],'Discounted day pass not granted');
expect($day['transactions'][0]['amountMinor']===500,'Day-pass revenue inflated');
$session['amount_total']=499;
$http->responses['/v1/checkout/sessions/cs_test_one']=$session;
denied(fn()=>$reader->snapshot($target),'purchase_amount_mismatch');
echo "PASS: discounted day pass, month/year first invoice, full-price renewals, amount tampering and actual revenue.\n";
$http->responses['/v1/checkout/sessions']=$list([['id'=>'cs_test_paid','object'=>'checkout.session','payment_status'=>'paid',
    'metadata'=>['firebase_project'=>'eggo-dfbed','environment'=>'sandbox','firebase_uid'=>'alice']]]);
expect($billing->hasPaid('alice','cus_alice'),'Paid Checkout did not consume welcome offer');
expect(!$billing->hasPaid('bob','cus_alice'),'Another user consumed welcome offer');
$http->responses['/v1/checkout/sessions']['data'][0]['metadata']['firebase_project']='health-plus-plus';
expect(!$billing->hasPaid('alice','cus_alice'),'Another product consumed EggO welcome offer');
