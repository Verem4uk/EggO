<?php
declare(strict_types=1);
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $config = require __DIR__ . '/../private/analytics-config.php';
    if (($config['environment'] ?? '') !== 'sandbox' || ($config['enabled'] ?? true) !== false) {
        throw new \EggO\Payments\Problem(503, 'disabled_sandbox_validation_required');
    }
    $config['enabled'] = true;
    $now = time();
    $record = ['analytics' => ['consent' => true, 'clientId' => '9999.' . $now, 'sessionId' => (string)$now, 'capturedAt' => $now],
        'transactions' => [['id' => 'in_validation_' . bin2hex(random_bytes(8)), 'offer' => 'subscription', 'level' => 0,
            'amountMinor' => 5000, 'paidAt' => $now, 'refunds' => []]]];
    $directory = __DIR__ . '/../.tools/analytics-validation-' . bin2hex(random_bytes(8));
    $outbox = new \EggO\Payments\AnalyticsOutbox($directory, $config, 'sandbox');
    $outbox->record($record);
    $jobs = glob($directory . '/*.json');
    $job = count($jobs) === 1 ? json_decode(file_get_contents($jobs[0]), true) : null;
    if (($job['state'] ?? '') !== 'validated') throw new \EggO\Payments\Problem(503, 'analytics_payload_validation_failed');
    echo "PASS: Measurement Protocol debug validation returned no format errors. No event was collected into reports.\n";
    echo "This validates the payload, not report ingestion or property access. Existing configuration remains disabled.\n";
} catch (\EggO\Payments\Problem $error) { fwrite(STDERR, $error->reason . "\n"); exit(1); }
catch (Throwable $error) { fwrite(STDERR, 'Analytics validation failed (' . get_class($error) . ").\n"); exit(1); }
