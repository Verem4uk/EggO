<?php
declare(strict_types=1);
require __DIR__.'/../private/vendor/autoload.php';
use EggO\Payments\{FirebaseRegistration, GoogleAccessToken, JsonFiles, WelcomeOffer};
$idToken = null; $failed = false;
function request(string $url, array $data): array {
    $curl = curl_init($url);
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>json_encode($data,JSON_THROW_ON_ERROR),CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20]);
    $raw = curl_exec($curl); $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    if ($status !== 200 || !is_string($raw)) throw new RuntimeException('Auth HTTP '.$status);
    return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
}
try {
    $config = require __DIR__.'/../private/config.php';
    $accountPath = __DIR__.'/../private/firebase-service-account.json';
    $account = json_decode(file_get_contents($accountPath),true,16,JSON_THROW_ON_ERROR);
    preg_match('/apiKey:\s*"([^"]+)"/',file_get_contents(__DIR__.'/../../Assets/WebGLTemplates/EggOAccount/firebase-config.js'),$matches);
    $url = 'https://identitytoolkit.googleapis.com/v1/accounts:';
    $uid = 'eggo-welcome-test-'.bin2hex(random_bytes(8));
    $jwt = \Firebase\JWT\JWT::encode(['iss'=>$account['client_email'],'sub'=>$account['client_email'],
        'aud'=>'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit',
        'iat'=>time(),'exp'=>time()+3600,'uid'=>$uid],$account['private_key'],'RS256');
    $auth = request($url.'signInWithCustomToken?key='.$matches[1],['token'=>$jwt,'returnSecureToken'=>true]);
    $idToken = $auth['idToken'];
    $files = new JsonFiles(__DIR__.'/../.tools/welcome-registration');
    $registration = new FirebaseRegistration($config['firebaseProjectId'],new GoogleAccessToken($accountPath,$config['firebaseProjectId'],$files,'https://www.googleapis.com/auth/cloud-platform'),$files);
    $created = $registration->createdAt($uid);
    if (abs(time()-$created)>60) throw new RuntimeException('Incorrect registration date');
    $offer = new WelcomeOffer($registration->createdAt(...),fn()=>false);
    $quote = $offer->quote($uid);
    if (!$quote['eligible'] || $quote['percentOff']!==50 || $quote['expiresAt']!==$created+604800) throw new RuntimeException('Incorrect quote');
    echo "PASS: real Firebase Auth registration lookup, authoritative seven-day deadline and 50% welcome quote.\n";
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR,'Registration test failed ('.get_class($e).($e instanceof \EggO\Payments\Problem ? ': '.$e->reason : '').").\n");
} finally {
    if ($idToken) {
        try {request($url.'delete?key='.$matches[1],['idToken'=>$idToken]); echo "Temporary Auth user removed.\n";}
        catch (Throwable) {$failed=true;fwrite(STDERR,"Temporary Auth cleanup failed.\n");}
    }
}
exit($failed?1:0);
