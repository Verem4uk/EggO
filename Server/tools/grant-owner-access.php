<?php
declare(strict_types=1);
// Local operator tool. No purchases, Stripe calls, Auth roles or progress writes.
require __DIR__.'/../private/vendor/autoload.php';
use EggO\Payments\{GoogleAccessToken, JsonFiles};
try {
    $email = $argv[1] ?? '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('An exact Google account email is required');
    $apply = in_array('--apply', $argv, true);
    $config = require __DIR__.'/../private/config.php';
    $project = $config['firebaseProjectId'];
    $files = new JsonFiles(__DIR__.'/../.tools/owner-access');
    $token = (new GoogleAccessToken(__DIR__.'/../private/firebase-service-account.json', $project, $files,
        'https://www.googleapis.com/auth/cloud-platform'))->get();
    $request = function(string $method, string $url, ?array $body=null, bool $missing=false) use ($token): ?array {
        $curl=curl_init($url);
        curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
        if ($body!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
        $raw=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        if ($status===404 && $missing) return null;
        if (!is_string($raw)||$status<200||$status>=300) throw new RuntimeException('Operator request HTTP '.$status);
        return json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    };
    $lookup=$request('POST','https://identitytoolkit.googleapis.com/v1/projects/'.rawurlencode($project).'/accounts:lookup',['email'=>[$email]]);
    $users=$lookup['users']??[];
    if (count($users)!==1 || strcasecmp($users[0]['email']??'',$email)!==0) throw new RuntimeException('Exact account not found; sign in with Google first');
    $user=$users[0];$uid=$user['localId'];
    if (empty($user['emailVerified']) || !empty($user['disabled']) || !in_array('google.com',array_column($user['providerUserInfo']??[],'providerId'),true)) throw new RuntimeException('An enabled verified Google account is required');
    $root='projects/'.$project.'/databases/(default)/documents';
    $base='https://firestore.googleapis.com/v1/'.$root;
    $writes=[];$profiles=[];$summary=[];
    foreach (['eggoSandboxUsers'=>'sandbox','eggoUsers'=>'live'] as $collection=>$environment) {
        $profile=$collection.'/'.$uid;
        $profiles[$profile]=$request('GET',$base.'/'.$profile,null,true);
        $name=$root.'/'.$profile.'/entitlements/current';
        $existing=$request('GET','https://firestore.googleapis.com/v1/'.$name,null,true);
        if (isset($existing['fields']['environment']['stringValue']) && $existing['fields']['environment']['stringValue']!==$environment) throw new RuntimeException('Unexpected grant environment');
        $fields=['permanent'=>['booleanValue'=>true],'manualPermanent'=>['booleanValue'=>true],
            'environment'=>['stringValue'=>$environment]];
        $writes[]=['update'=>['name'=>$name,'fields'=>$fields],
            'updateMask'=>['fieldPaths'=>array_keys($fields)],
            'currentDocument'=>$existing ? ['updateTime'=>$existing['updateTime']] : ['exists'=>false]];
        $summary[]=['environment'=>$environment,'completedLevel'=>(int)($profiles[$profile]['fields']['completedLevel']['integerValue']??0),
            'alreadyPermanent'=>($existing['fields']['permanent']['booleanValue']??false)===true,
            'operatorGrant'=>($existing['fields']['manualPermanent']['booleanValue']??false)===true];
    }
    if ($apply) {
        $request('POST',$base.':commit',['writes'=>$writes]);
        foreach ($profiles as $path=>$before) {
            // Progress may legitimately change while the user is playing. The
            // commit above addresses only entitlements, never the profile.
            $grant=$request('GET',$base.'/'.$path.'/entitlements/current');
            if (($grant['fields']['permanent']['booleanValue']??false)!==true || ($grant['fields']['manualPermanent']['booleanValue']??false)!==true) throw new RuntimeException('Grant verification failed');
        }
    }
    echo json_encode(['applied'=>$apply,'accountFound'=>true,'verifiedGoogle'=>true,'access'=>$summary,
        'purchasesCreated'=>0,'progressChanged'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $e) {fwrite(STDERR,'Owner grant failed: '.($e instanceof \EggO\Payments\Problem ? $e->reason : $e->getMessage())."\n");exit(1);}
