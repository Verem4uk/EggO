<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/vendor/autoload.php';
try {
    $payment = require __DIR__ . '/config.php';
    $config = is_file(__DIR__ . '/analytics-config.php') ? require __DIR__ . '/analytics-config.php' : ['enabled' => false];
    $environment = \EggO\Payments\PaymentEnvironment::config($payment);
    if (($config['environment'] ?? '') !== $environment) throw new \EggO\Payments\Problem(503, 'analytics_environment_mismatch');
    if (($config['enabled'] ?? false) !== true) { echo "Reporting disabled. Set up the existing Firebase-linked stream before enabling it.\n"; exit; }
    $outbox = new \EggO\Payments\AnalyticsOutbox($payment['dataDirectory'] . '/analytics', $config, $environment);
    echo json_encode($outbox->drain(25), JSON_THROW_ON_ERROR) . "\n";
} catch (\EggO\Payments\Problem $error) { fwrite(STDERR, $error->reason . "\n"); exit(1); }
catch (Throwable $error) { fwrite(STDERR, 'Analytics retry failed (' . get_class($error) . ").\n"); exit(1); }
