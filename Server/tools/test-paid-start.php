<?php
declare(strict_types=1);
// Uses real Firestore rules and a temporary Auth identity. No Stripe calls.
require __DIR__ . '/../private/vendor/autoload.php';
use EggO\Payments\{FirestoreLedger, GoogleAccessToken, JsonFiles};
$idToken = null; $paths = []; $http = null; $admin = null; $apiKey = ''; $checks = 0; $failed = false;
try {
    $config = require __DIR__ . '/../private/config.php';
    $project = $config['firebaseProjectId'];
    $account = json_decode(file_get_contents(__DIR__ . '/../private/firebase-service-account.json'), true, 16, JSON_THROW_ON_ERROR);
    if ($account['project_id'] !== $project) throw new RuntimeException('Wrong project');
    preg_match('/apiKey:\s*"([^"]+)"/', file_get_contents(__DIR__ . '/../../Assets/WebGLTemplates/EggOAccount/firebase-config.js'), $match);
    $apiKey = $match[1];
    $http = function(string $method, string $url, ?array $body, string $token = ''): array {
        $curl = curl_init($url);
        $headers = ['Content-Type: application/json']; if ($token !== '') $headers[] = 'Authorization: Bearer ' . $token;
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 25, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        $response = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($response === false) throw new RuntimeException('Connection failed');
        return [$status, json_decode($response, true) ?? []];
    };
    $expect = function(int $actual, int $expected, string $stage) use (&$checks): void {
        if ($actual !== $expected) throw new RuntimeException($stage . ': HTTP ' . $actual . ', expected ' . $expected);
        $checks++;
    };
    $uid = 'eggo-start-test-' . bin2hex(random_bytes(8));
    $custom = \Firebase\JWT\JWT::encode(['iss' => $account['client_email'], 'sub' => $account['client_email'],
        'aud' => 'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit',
        'iat' => time(), 'exp' => time() + 3600, 'uid' => $uid], $account['private_key'], 'RS256');
    [$status, $auth] = $http('POST', 'https://identitytoolkit.googleapis.com/v1/accounts:signInWithCustomToken?key=' . $apiKey,
        ['token' => $custom, 'returnSecureToken' => true]);
    $expect($status, 200, 'Temporary Auth sign-in'); $idToken = $auth['idToken'];
    $admin = (new GoogleAccessToken(__DIR__ . '/../private/firebase-service-account.json', $project,
        new JsonFiles(__DIR__ . '/../.tools/paid-start-test')))->get();
    $base = 'https://firestore.googleapis.com/v1/projects/' . $project . '/databases/(default)/documents';
    $root = 'projects/' . $project . '/databases/(default)/documents/';
    $commit = function(string $path, array $fields, array $timeFields = [], bool $privileged = false, ?array $mask = null) use ($http, $base, $root, $admin, $idToken): array {
        $write = ['update' => ['name' => $root . $path, 'fields' => $fields]];
        if ($timeFields) $write['updateTransforms'] = array_map(fn($field) => ['fieldPath' => $field, 'setToServerValue' => 'REQUEST_TIME'], $timeFields);
        if ($mask !== null) $write['updateMask'] = ['fieldPaths' => $mask];
        return $http('POST', $base . ':commit', ['writes' => [$write]], $privileged ? $admin : $idToken);
    };
    foreach (['eggoSandboxUsers', 'eggoUsers'] as $collection) {
        $profile = $collection . '/' . $uid;
        $grant = $profile . '/entitlements/current'; $start = $profile . '/levelStarts/3';
        foreach ([$profile, $grant, $start, $profile . '/levelStarts/4'] as $path) $paths[] = $path;
        [$status] = $commit($profile, FirestoreLedger::fields(['schemaVersion' => 1, 'completedLevel' => 2, 'cycle' => 0, 'progressRevision' => 0]), ['createdAt', 'updatedAt'], true);
        $expect($status, 200, $collection . ' fixture profile');
        [$status] = $commit($start, FirestoreLedger::fields(['level' => 3, 'cycle' => 0]), ['startedAt']);
        $expect($status, 403, $collection . ' deny unpaid start');
        $grantFields = fn(int $expiry) => ['permanent' => ['booleanValue' => false], 'subscriptionExpiresAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z', 0)],
            'levelExpiresAt' => ['mapValue' => ['fields' => ['3' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z', $expiry)]]]]];
        [$status] = $commit($grant, $grantFields(time() + 600), [], true); $expect($status, 200, 'Fixture day pass');
        [$status] = $commit($start, FirestoreLedger::fields(['level' => 3, 'cycle' => 0]), ['startedAt']);
        $expect($status, 200, $collection . ' acknowledge authorized start (requires new rules)');
        [$status] = $commit($start, ['level' => ['integerValue' => '3'], 'cycle' => ['integerValue' => '0'], 'startedAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z', time()-3600)]]);
        $expect($status, 403, 'Deny forged start timestamp');
        [$status] = $commit($profile . '/levelStarts/4', FirestoreLedger::fields(['level' => 4, 'cycle' => 0]), ['startedAt']);
        $expect($status, 403, 'Deny next-level start without its purchase');
        [$status] = $commit($grant, $grantFields(time()-10), [], true); $expect($status, 200, 'Expire fixture day pass');
        [$status] = $commit($profile, FirestoreLedger::fields(['completedLevel' => 3, 'cycle' => 0, 'progressRevision' => 1]), ['updatedAt'], false, ['completedLevel', 'cycle', 'progressRevision']);
        $expect($status, 200, $collection . ' save completion after expiry');
        [$status] = $commit($start, FirestoreLedger::fields(['level' => 3, 'cycle' => 0]), ['startedAt']);
        $expect($status, 403, 'Deny another start using expired pass');
        [$status] = $commit($profile, FirestoreLedger::fields(['completedLevel' => 4, 'cycle' => 0, 'progressRevision' => 2]), ['updatedAt'], false, ['completedLevel', 'cycle', 'progressRevision']);
        $expect($status, 403, 'Deny next-level completion without purchase/start');
        [$status, $document] = $http('GET', $base . '/' . $profile, null, $idToken); $expect($status, 200, 'Read own saved progress');
        if (($document['fields']['completedLevel']['integerValue'] ?? '') !== '3') throw new RuntimeException('Wrong saved completion'); $checks++;
        [$status] = $http('DELETE', $base . '/' . $start, null, $idToken); $expect($status, 403, 'Start proof cannot be erased by client');
        [$status] = $http('GET', $base . '/' . $collection . '/another-user', null, $idToken); $expect($status, 403, 'Cross-account read denied');
    }
    echo "PASS: $checks real Firestore/Auth checks; expiry completion, denied replay/next level, server timestamps and ownership.\n";
} catch (Throwable $failure) {
    $failed = true; fwrite(STDERR, 'Paid start test failed: ' . $failure->getMessage() . "\n");
} finally {
    if ($http && $admin) foreach (array_reverse($paths) as $path) {
        if (!preg_match('~^eggo(?:Sandbox)?Users/eggo-start-test-[a-f0-9]{16}(?:/(?:entitlements/current|levelStarts/[34]))?$~D', $path)) { $failed = true; continue; }
        [$status] = $http('DELETE', $base . '/' . $path, null, $admin);
        if (!in_array($status, [200, 404], true)) { $failed = true; fwrite(STDERR, "Test fixture cleanup failed: HTTP $status\n"); }
    }
    if ($http && $idToken) {
        [$status] = $http('POST', 'https://identitytoolkit.googleapis.com/v1/accounts:delete?key=' . $apiKey, ['idToken' => $idToken]);
        if ($status !== 200) { $failed = true; fwrite(STDERR, "Temporary Auth cleanup failed: HTTP $status\n"); }
    }
    echo "Temporary fixtures cleanup finished. No real user or Stripe purchase was changed.\n";
}
exit($failed ? 1 : 0);
