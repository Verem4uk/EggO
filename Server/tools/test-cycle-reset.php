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
    $uid = 'eggo-cycle-test-' . bin2hex(random_bytes(8));
    $custom = \Firebase\JWT\JWT::encode(['iss' => $account['client_email'], 'sub' => $account['client_email'],
        'aud' => 'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit',
        'iat' => time(), 'exp' => time() + 3600, 'uid' => $uid], $account['private_key'], 'RS256');
    [$status, $auth] = $http('POST', 'https://identitytoolkit.googleapis.com/v1/accounts:signInWithCustomToken?key=' . $apiKey,
        ['token' => $custom, 'returnSecureToken' => true]);
    $expect($status, 200, 'Temporary Auth sign-in'); $idToken = $auth['idToken'];
    $admin = (new GoogleAccessToken(__DIR__ . '/../private/firebase-service-account.json', $project,
        new JsonFiles(__DIR__ . '/../.tools/cycle-reset-test')))->get();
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
        $grant = $profile . '/entitlements/current'; $start = $profile . '/levelStarts/7';
        $purchase = $profile . '/purchases/cycle-fixture';
        foreach ([$profile, $grant, $start, $purchase] as $path) $paths[] = $path;
        [$status] = $commit($profile, FirestoreLedger::fields(['schemaVersion' => 1, 'completedLevel' => 7, 'cycle' => 0, 'progressRevision' => 0]), ['createdAt', 'updatedAt'], true);
        $expect($status, 200, 'Create completed-cycle fixture');
        $grantFields = fn(bool $active) => ['permanent' => ['booleanValue' => $active],
            'subscriptionExpiresAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z', $active ? time()+3600 : 0)],
            'levelExpiresAt' => ['mapValue' => ['fields' => ['7' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z', $active ? time()+86400 : 0)]]]]];
        [$status] = $commit($grant, $grantFields(true), [], true); $expect($status, 200, 'Create isolated grants');
        [$status] = $commit($purchase, FirestoreLedger::fields(['offer' => 'subscription', 'amountMinor' => 5000]), [], true); $expect($status, 200, 'Create isolated purchase');
        [, $beforeGrant] = $http('GET', $base . '/' . $grant, null, $admin);
        [, $beforePurchase] = $http('GET', $base . '/' . $purchase, null, $admin);
        $progress = function(int $level, int $cycle, int $revision) use ($commit, $profile): array {
            return $commit($profile, FirestoreLedger::fields(['completedLevel' => $level, 'cycle' => $cycle, 'progressRevision' => $revision]), ['updatedAt'], false, ['completedLevel', 'cycle', 'progressRevision']);
        };
        [$status] = $progress(0, 1, 1); $expect($status, 200, $collection . ' reset completed cycle');
        [, $afterGrant] = $http('GET', $base . '/' . $grant, null, $admin);
        [, $afterPurchase] = $http('GET', $base . '/' . $purchase, null, $admin);
        if ($beforeGrant != $afterGrant || $beforePurchase != $afterPurchase) throw new RuntimeException('Reset changed purchases or paid expiry'); $checks++;
        [$status] = $progress(7, 0, 2); $expect($status, 403, 'Deny old-cycle completion');
        [$status] = $commit($profile, FirestoreLedger::fields(['completedLevel' => 7]), ['updatedAt'], false, ['completedLevel']);
        $expect($status, 403, 'Deny old client without a new progress revision');
        [$status] = $progress(0, 2, 2); $expect($status, 403, 'Deny reset before completing next cycle');
        [$status] = $progress(1, 1, 2); $expect($status, 200, 'Save first level of new cycle');
        [$status] = $commit($start, FirestoreLedger::fields(['level' => 7, 'cycle' => 1]), ['startedAt']); $expect($status, 200, 'Start proof belongs to new cycle');
        [$status] = $commit($grant, $grantFields(false), [], true); $expect($status, 200, 'Expire fixture grants');
        [$status] = $commit($profile, FirestoreLedger::fields(['completedLevel' => 6, 'cycle' => 1, 'progressRevision' => 3]), ['updatedAt'], true, ['completedLevel', 'cycle', 'progressRevision']); $expect($status, 200, 'Set isolated completion boundary');
        [$status] = $progress(7, 1, 4); $expect($status, 200, 'Finish begun level after expiry within its cycle');
        [$status] = $progress(0, 2, 5); $expect($status, 200, 'Reset next completed cycle');
        [$status] = $progress(7, 2, 6); $expect($status, 403, 'Old receipt cannot complete a later cycle');
        [$status] = $commit($grant, $grantFields(true)); $expect($status, 403, 'Reset cannot grant paid access');
        [$status] = $http('DELETE', $base . '/' . $purchase, null, $idToken); $expect($status, 403, 'User cannot erase purchases');
    }
    echo "PASS: $checks Firestore/Auth cycle checks; completed-only reset, purchase preservation, stale-write rejection and cycle-scoped expiry completion.\n";
} catch (Throwable $failure) {
    $failed = true; fwrite(STDERR, 'Cycle reset test failed: ' . $failure->getMessage() . "\n");
} finally {
    if ($http && $admin) foreach (array_reverse($paths) as $path) {
        if (!preg_match('~^eggo(?:Sandbox)?Users/eggo-cycle-test-[a-f0-9]{16}(?:/(?:entitlements/current|levelStarts/7|purchases/cycle-fixture))?$~D', $path)) { $failed = true; continue; }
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
