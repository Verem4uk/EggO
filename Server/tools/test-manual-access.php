<?php
declare(strict_types=1);
require __DIR__.'/../private/vendor/autoload.php';
use EggO\Payments\{FirestoreLedger, GoogleAccessToken, JsonFiles};
$paths=[];$http=null;$failed=false;
try {
    $config=require __DIR__.'/../private/config.php';$project=$config['firebaseProjectId'];
    $credential=new GoogleAccessToken(__DIR__.'/../private/firebase-service-account.json',$project,new JsonFiles(__DIR__.'/../.tools/manual-access-test'));
    $token=$credential->get();
    $root='projects/'.$project.'/databases/(default)/documents';$base='https://firestore.googleapis.com/v1/'.$root;
    $http=function(string $method,string $path,?array $body=null)use($base,$token):array{
        $curl=curl_init($base.$path);
        curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>[
            'Authorization: Bearer '.$token,'Content-Type: application/json'],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20]);
        if($body!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
        $raw=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        if(!is_string($raw)||!in_array($status,[200,404],true))throw new RuntimeException('Fixture HTTP '.$status);
        return json_decode($raw,true)??[];
    };
    $run=bin2hex(random_bytes(8));$uid='eggo-manual-test-'.$run;
    $path='/eggoSandboxUsers/'.$uid.'/entitlements/current';$paths[]=$path;
    $http('POST',':commit',['writes'=>[['update'=>['name'=>$root.$path,'fields'=>FirestoreLedger::fields([
        'environment'=>'sandbox','permanent'=>true,'manualPermanent'=>true])],'currentDocument'=>['exists'=>false]]]]);
    $ledger=new FirestoreLedger($project,$credential);
    $purchase=['environment'=>'sandbox','offer'=>'level_24h','level'=>3,'expiresAt'=>time()+86400,'revoked'=>false];
    $paths[]='/eggoSandboxUsers/'.$uid.'/purchases/'.hash('sha256','test-pass');
    foreach(['paid','refund']as$stage){
        $event='evt_manual_'.$run.'_'.$stage;$paths[]='/eggoSandboxEvents/'.hash('sha256',$event);
        $ledger->apply($event,$uid,'test-pass',[...$purchase,'revoked'=>$stage==='refund']);
        $access=$ledger->access($uid);
        if(!$access['permanent']||!$access['manualPermanent'])throw new RuntimeException('Webhook removed operator access');
        if($stage==='refund'&&$access['levelExpiresAt'][3]!==0)throw new RuntimeException('Paid grant was not revoked independently');
    }
    echo "PASS: permanent operator access survives paid-access recalculation and refund; separate paid grant still revokes.\n";
}catch(Throwable $e){$failed=true;fwrite(STDERR,'Manual access test failed ('.get_class($e).").\n");}
finally{
    if($http)foreach(array_reverse($paths)as$path){try{$http('DELETE',$path);}catch(Throwable){$failed=true;}}
    echo "Isolated test documents removed. No real user changed.\n";
}
exit($failed?1:0);
