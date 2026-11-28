<?php
declare(strict_types=1);
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $config = require __DIR__ . '/../private/config.php';
    $files = new \EggO\Payments\JsonFiles(__DIR__ . '/../.tools/firebase-check');
    $token = new \EggO\Payments\GoogleAccessToken(__DIR__ . '/../private/firebase-service-account.json', $config['firebaseProjectId'], $files);
    $ledger = new \EggO\Payments\FirestoreLedger($config['firebaseProjectId'], $token);
    $ledger->access('eggo-connection-check');
    echo "PASS: service account project matches; OAuth and Firestore read connection verified. No documents were written.\n";
} catch (\EggO\Payments\Problem $error) {
    fwrite(STDERR, 'Firebase check failed: ' . $error->reason . ".\n"); exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Firebase check failed (' . get_class($error) . ").\n"); exit(1);
}
