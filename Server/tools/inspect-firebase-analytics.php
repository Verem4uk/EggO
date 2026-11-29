<?php
declare(strict_types=1);
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $config = require __DIR__ . '/../private/config.php';
    $token = new \EggO\Payments\GoogleAccessToken(__DIR__ . '/../private/firebase-service-account.json', $config['firebaseProjectId'],
        new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/analytics-inspect'), 'https://www.googleapis.com/auth/firebase');
    $curl = curl_init('https://firebase.googleapis.com/v1beta1/projects/' . rawurlencode($config['firebaseProjectId']) . '/analyticsDetails');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token->get()], CURLOPT_TIMEOUT => 15]);
    $body = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($body === false || $status !== 200) { echo 'Analytics link read HTTP ' . $status . ". No changes made.\n"; exit(1); }
    $details = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    $result = ['project' => $config['firebaseProjectId'], 'propertyId' => $details['analyticsProperty']['id'] ?? null, 'streams' => []];
    foreach ($details['streamMappings'] ?? [] as $mapping) $result['streams'][] = [
        'measurementId' => $mapping['measurementId'] ?? null, 'streamId' => $mapping['streamId'] ?? null];
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) { fwrite(STDERR, 'Analytics inspection failed (' . get_class($error) . ").\n"); exit(1); }
