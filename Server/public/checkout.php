<?php
declare(strict_types=1);

// Public endpoint. Default layout:
// /home/USER/payment-services/eggo/ (private EggO application)
// /home/USER/www/EggO/api/      (this public directory)
// EGGO_PAYMENT_ROOT may override the private location for local testing.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$stage = 'bootstrap';
try {
    $privateRoot = realpath(getenv('EGGO_PAYMENT_ROOT') ?: dirname(__DIR__, 3) . '/payment-services/eggo');
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (!$privateRoot || !$documentRoot) { throw new RuntimeException('private_application_missing'); }
    $privateNormal = str_replace('\\', '/', $privateRoot) . '/';
    $publicNormal = str_replace('\\', '/', $documentRoot) . '/';
    if (DIRECTORY_SEPARATOR === '\\') { $privateNormal = strtolower($privateNormal); $publicNormal = strtolower($publicNormal); }
    if (str_starts_with($privateNormal, $publicNormal)) { throw new RuntimeException('private_application_is_public'); }
    if (!is_file($privateRoot . '/vendor/autoload.php')) { throw new RuntimeException('dependencies_missing'); }
    $bootstrap = require $privateRoot . '/bootstrap.php';
    $app = $bootstrap();
    $origin = \EggO\Payments\CheckoutRequest::origin($_SERVER, $app['config']['allowedOrigins']);
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type');
        http_response_code(204);
        exit;
    }
    $body = file_get_contents('php://input', false, null, 0, 4097);
    $stage = 'request';
    $request = \EggO\Payments\CheckoutRequest::parse($_SERVER, $body === false ? '' : $body);
    $app['files']->limit('ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 60);
    $stage = 'identity';
    $uid = $app['identity']->verify($request['token']);
    $app['files']->limit('uid:' . $uid, 10, 60);
    $stage = 'checkout';
    echo json_encode($app['checkout']->create($uid, $request['input']), JSON_THROW_ON_ERROR);
} catch (\EggO\Payments\Problem $failure) {
    http_response_code($failure->status);
    if ($failure->status === 405) { header('Allow: POST, OPTIONS'); }
    if ($failure->status === 429) { header('Retry-After: 60'); }
    echo json_encode(['error' => $failure->reason]);
} catch (Throwable $failure) {
    // Do not return/log exception messages, HTTP bodies, tokens or key material.
    $reference = bin2hex(random_bytes(8));
    error_log('EggO checkout [' . $reference . '] ' . $stage . ' ' . get_class($failure));
    http_response_code(503);
    echo json_encode(['error' => 'checkout_unavailable', 'reference' => $reference]);
}
