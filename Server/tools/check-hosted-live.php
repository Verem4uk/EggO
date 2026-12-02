<?php
declare(strict_types=1);
// Functional production check: temporary Auth/customer, unpaid Checkout, then expire/delete.
// Never enters card details, confirms a PaymentIntent or creates a paid purchase.
require __DIR__.'/../private/vendor/autoload.php';
$token=null;$checkout=null;$customer=null;$stripe=null;$failed=false;$checks=0;
function liveHttp(string $url, array $data, array $headers=[]):array{
    $curl=curl_init($url);curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>array_merge(['Content-Type: application/json'],$headers),CURLOPT_POSTFIELDS=>json_encode($data,JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>25,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
    $raw=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    if(!is_string($raw))throw new RuntimeException('Request failed');
    return [$status,json_decode($raw,true,32,JSON_THROW_ON_ERROR)];
}
function liveExpect(bool $condition,string $stage):void{global $checks;if(!$condition)throw new RuntimeException($stage);$checks++;}
try{
    $config=require __DIR__.'/../private/config.live.php';\EggO\Payments\PaymentEnvironment::key($config['stripeSecretKey'],'live');
    $stripe=new \Stripe\StripeClient($config['stripeSecretKey']);
    $service=json_decode(file_get_contents(__DIR__.'/../private/firebase-service-account.json'),true,16,JSON_THROW_ON_ERROR);
    preg_match('/apiKey:\s*"([^"]+)"/',file_get_contents(__DIR__.'/../../Assets/WebGLTemplates/EggOAccount/firebase-config.js'),$matches);$apiKey=$matches[1];
    $uid='eggo-live-readiness-'.bin2hex(random_bytes(8));
    $jwt=\Firebase\JWT\JWT::encode(['iss'=>$service['client_email'],'sub'=>$service['client_email'],
        'aud'=>'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit',
        'iat'=>time(),'exp'=>time()+3600,'uid'=>$uid],$service['private_key'],'RS256');
    [$code,$auth]=liveHttp('https://identitytoolkit.googleapis.com/v1/accounts:signInWithCustomToken?key='.$apiKey,['token'=>$jwt,'returnSecureToken'=>true]);
    liveExpect($code===200,'Temporary Auth');$token=$auth['idToken'];
    $headers=['Origin: https://verlema.life','Authorization: Bearer '.$token];$base='https://verlema.life/EggO/api/';
    [$code,$access]=liveHttp($base.'account.php',['action'=>'access'],$headers);
    liveExpect($code===200&&$access['environment']==='live'&&!$access['access']['permanent'],'Live access boundary');
    [$code,$offer]=liveHttp($base.'account.php',['action'=>'welcome'],$headers);
    liveExpect($code===200&&$offer['environment']==='live'&&$offer['welcome']['eligible']&&$offer['welcome']['percentOff']===50,'Welcome eligibility');
    $input=['offer'=>'level_24h','level'=>3,'requestId'=>bin2hex(random_bytes(16)),'locale'=>'en','environment'=>'sandbox','expectedAmountMinor'=>500];
    [$code,$result]=liveHttp($base.'checkout.php',$input,$headers);
    liveExpect($code===409&&$result['error']==='environment_mismatch','Reject stale sandbox clients');
    $input['environment']='live';
    [$code,$result]=liveHttp($base.'checkout.php',$input,$headers);
    liveExpect($code===200&&$result['environment']==='live'&&str_starts_with($result['checkoutSessionId'],'cs_live_'),'Live unpaid Checkout creation');
    $checkout=$result['checkoutSessionId'];$session=$stripe->checkout->sessions->retrieve($checkout);$customer=$session->customer;
    liveExpect($session->livemode&&$session->payment_status==='unpaid'&&$session->amount_total===500,'Actual 5 PLN welcome price');
    [$code,$result]=liveHttp($base.'checkout-status.php',['sessionId'=>$checkout,'cancel'=>false],$headers);
    liveExpect($code===200&&$result['environment']==='live'&&$result['state']==='pending','Unpaid Checkout gives no access');
    [$code,$result]=liveHttp($base.'checkout-status.php',['sessionId'=>$checkout,'cancel'=>true],$headers);
    liveExpect($code===200&&$result['state']==='cancelled','Cancel unpaid Checkout');$checkout=null;
    [$code,$offer]=liveHttp($base.'account.php',['action'=>'welcome'],$headers);
    liveExpect($code===200&&$offer['welcome']['eligible'],'Cancellation preserves first-purchase discount');
    foreach([true,false]as$mode){
        $event=['id'=>'evt_readiness_'.bin2hex(random_bytes(8)),'object'=>'event','livemode'=>$mode,'type'=>'eggo.readiness','data'=>['object'=>['id'=>'readiness']]];
        $body=json_encode($event,JSON_THROW_ON_ERROR);$time=time();$signature='t='.$time.',v1='.hash_hmac('sha256',$time.'.'.$body,$config['stripeWebhookSecret']);
        [$code,$response]=liveHttp($base.'webhook.php',$event,['Stripe-Signature: '.$signature]);
        liveExpect($mode ? $code===200&&($response['received']??false) : $code===400&&($response['error']??'')==='live_event_required','Live webhook signing/mode boundary');
    }
    echo "PASS: $checks hosted live checks: Auth, isolated access, 50% welcome, actual unpaid 5 PLN Checkout, cancellation and webhook signature. No card or money used.\n";
}catch(Throwable $e){$failed=true;fwrite(STDERR,'Hosted live check failed: '.($e instanceof \EggO\Payments\Problem?$e->reason:($e instanceof \Stripe\Exception\ApiErrorException?get_class($e):$e->getMessage()))."\n");}
finally{
    if($stripe&&$checkout){try{$stripe->checkout->sessions->expire($checkout);}catch(Throwable){$failed=true;}}
    if($stripe&&$customer){try{$stripe->customers->delete($customer);}catch(Throwable){$failed=true;}}
    if($token){try{[$code]=liveHttp('https://identitytoolkit.googleapis.com/v1/accounts:delete?key='.$apiKey,['idToken'=>$token]);if($code!==200)$failed=true;}catch(Throwable){$failed=true;}}
    echo "Temporary customer/Auth cleaned up; Checkout expired. No paid purchase or purchase analytics created.\n";
}
exit($failed?1:0);
