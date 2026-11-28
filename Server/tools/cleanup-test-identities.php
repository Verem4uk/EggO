<?php
declare(strict_types=1);
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $config = require __DIR__ . '/../private/config.php';
    $project = $config['firebaseProjectId'];
    if ($project !== 'eggo-dfbed') { throw new RuntimeException('Unexpected project'); }
    $files = new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/test-identity-cleanup');
    $token = new \EggO\Payments\GoogleAccessToken(__DIR__ . '/../private/firebase-service-account.json', $project, $files,
        'https://www.googleapis.com/auth/identitytoolkit https://www.googleapis.com/auth/userinfo.email');
    $request = function (string $method, string $suffix, ?array $body = null) use ($project, $token): array {
        $curl = curl_init('https://identitytoolkit.googleapis.com/v1/projects/' . $project . '/accounts:' . $suffix);
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token->get(), 'Content-Type: application/json'], CURLOPT_TIMEOUT => 20]);
        if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR)); }
        $response = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($response === false || $status !== 200) { throw new \EggO\Payments\Problem(503, 'identity_cleanup_http_' . $status); }
        return json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    };
    $targets = []; $page = '';
    do {
        $response = $request('GET', 'batchGet?maxResults=1000' . ($page ? '&nextPageToken=' . rawurlencode($page) : ''));
        foreach ($response['users'] ?? [] as $user) {
            if (preg_match('/^eggo-hosted-test-[a-f0-9]{16}$/D', $user['localId'] ?? '') &&
                (int)($user['createdAt'] ?? 0) > (time() - 14400) * 1000 && empty($user['email']) &&
                empty($user['phoneNumber']) && empty($user['providerUserInfo'])) { $targets[] = $user['localId']; }
        }
        $page = $response['nextPageToken'] ?? '';
    } while ($page);
    if (($argv[1] ?? '') === '--delete') {
        foreach ($targets as $uid) { $request('POST', 'delete', ['localId' => $uid]); }
        echo 'PASS: removed ' . count($targets) . " orphaned temporary test identities; real accounts excluded.\n";
    } else { echo 'Temporary test identities eligible for cleanup: ' . count($targets) . "\n"; }
} catch (\EggO\Payments\Problem $error) {
    fwrite(STDERR, 'Identity cleanup failed: ' . $error->reason . ".\n"); exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Identity cleanup failed (' . get_class($error) . ").\n"); exit(1);
}
