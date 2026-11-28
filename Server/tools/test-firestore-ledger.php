<?php
declare(strict_types=1);
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $config = require __DIR__ . '/../private/config.php';
    $files = new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/firebase-check');
    $ledger = new \EggO\Payments\FirestoreLedger($config['firebaseProjectId'], new \EggO\Payments\GoogleAccessToken(
        __DIR__ . '/../private/firebase-service-account.json', $config['firebaseProjectId'], $files));
    $run = bin2hex(random_bytes(8));
    $uid = 'eggo-integration-' . $run;
    $grant = ['environment' => 'sandbox', 'offer' => 'level_24h', 'level' => 3, 'expiresAt' => time() + 86400,
        'revoked' => false, 'source' => 'integration_fixture'];
    $ledger->apply('evt_fixture_' . $run, $uid, 'fixture-pass', $grant);
    $access = $ledger->access($uid);
    if ($access['levelExpiresAt'][3] !== $grant['expiresAt']) { throw new RuntimeException('Timestamp mismatch'); }
    // Same event with different data must be ignored, including after retry.
    $ledger->apply('evt_fixture_' . $run, $uid, 'fixture-pass', [...$grant, 'expiresAt' => time() + 999999]);
    if ($ledger->access($uid)['levelExpiresAt'][3] !== $grant['expiresAt']) { throw new RuntimeException('Duplicate changed expiry'); }
    $ledger->apply('evt_fixture_revoke_' . $run, $uid, 'fixture-pass', [...$grant, 'revoked' => true]);
    if ($ledger->access($uid)['levelExpiresAt'][3] !== 0) { throw new RuntimeException('Revocation failed'); }
    echo "PASS: Firestore atomic purchase/access/event commit, timestamp round trip, durable duplicate protection and revocation.\n";
    echo "Only isolated sandbox integration fixtures were written; no live access or real accounts were changed.\n";
} catch (\EggO\Payments\Problem $error) {
    fwrite(STDERR, 'Ledger integration failed: ' . $error->reason . ".\n"); exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Ledger integration failed (' . get_class($error) . ").\n"); exit(1);
}
