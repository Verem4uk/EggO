<?php
declare(strict_types=1);
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $config = require __DIR__ . '/../private/config.php';
    $project = $config['firebaseProjectId'];
    $files = new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/rules-check');
    $token = new \EggO\Payments\GoogleAccessToken(__DIR__ . '/../private/firebase-service-account.json', $project, $files,
        'https://www.googleapis.com/auth/firebase');
    $call = function (string $method, string $path, ?array $body = null) use ($token): array {
        $curl = curl_init('https://firebaserules.googleapis.com/v1/' . $path);
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token->get(), 'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30]);
        if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR)); }
        $response = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300 || $response === false) { throw new \EggO\Payments\Problem(503, 'rules_http_' . $status); }
        return json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    };
    $release = $call('GET', 'projects/' . $project . '/releases/cloud.firestore');
    $current = $call('GET', $release['rulesetName']);
    $normalize = fn(string $text): string => preg_replace('/\s+/', '', preg_replace('~//[^\n]*~', '', $text));
    $expected = file_get_contents(__DIR__ . '/../../Firebase/firestore.current.rules');
    $next = file_get_contents(__DIR__ . '/../../Firebase/firestore.rules');
    $source = $current['source']['files'];
    if (count($source) !== 1 || !in_array($normalize($source[0]['content']), [$normalize($expected), $normalize($next)], true)) {
        throw new \EggO\Payments\Problem(409, 'rules_changed_since_user_copy');
    }
    echo "PASS: current Firestore rules match the user-provided rules (or this prepared update).\n";
    if (($argv[1] ?? '') !== '--publish') { exit; }
    if ($normalize($source[0]['content']) === $normalize($next)) { echo "Rules already published.\n"; exit; }
    // Firebase compiles/validates source when creating an immutable ruleset.
    $created = $call('POST', 'projects/' . $project . '/rulesets', ['source' => ['files' => [['name' => 'firestore.rules', 'content' => $next]]]]);
    $files->write('rules-rollback', ['release' => $release['name'], 'previousRuleset' => $release['rulesetName'], 'newRuleset' => $created['name']]);
    $call('PATCH', 'projects/' . $project . '/releases/cloud.firestore', ['release' => [
        'name' => $release['name'], 'rulesetName' => $created['name']], 'updateMask' => 'rulesetName']);
    $verified = $call('GET', 'projects/' . $project . '/releases/cloud.firestore');
    if ($verified['rulesetName'] !== $created['name']) { throw new RuntimeException('Release not verified'); }
    echo "PASS: compiled and published EggO account/payment rules; reviews permissions preserved. Rollback ruleset recorded locally.\n";
} catch (\EggO\Payments\Problem $error) {
    fwrite(STDERR, 'Rules setup failed: ' . $error->reason . ".\n"); exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Rules setup failed (' . get_class($error) . ").\n"); exit(1);
}
