<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    $root = realpath(getenv('EGGO_PAYMENT_ROOT') ?: dirname(__DIR__, 3) . '/payment-services/eggo');
    $public = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (!$root || !$public || str_starts_with(strtolower(str_replace('\\', '/', $root)) . '/', strtolower(str_replace('\\', '/', $public)) . '/')) {
        throw new RuntimeException('private_application_missing');
    }
    $bootstrap = require $root . '/bootstrap.php';
    $app = $bootstrap('account');
    $origin = \EggO\Payments\CheckoutRequest::origin($_SERVER, $app['config']['allowedOrigins']);
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type');
        http_response_code(204); exit;
    }
    $request = \EggO\Payments\CheckoutRequest::parse($_SERVER, file_get_contents('php://input', false, null, 0, 4097));
    $app['files']->limit('account-ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 60);
    $uid = $app['identity']->verify($request['token']);
    $app['files']->limit('account-uid:' . $uid, 20, 60);
    $input = $request['input'];
    if (array_keys($input) !== ['action']) { throw new \EggO\Payments\Problem(422, 'invalid_action'); }
    $response = match ($input['action']) {
        'access' => ['environment' => $app['environment'], 'access' => $app['ledger']->access($uid)],
        'portal' => $app['billing']->portal($uid),
        'welcome' => ['environment' => $app['environment'], 'welcome' => $app['welcome']->quote($uid)],
        default => throw new \EggO\Payments\Problem(422, 'invalid_action'),
    };
    echo json_encode($response, JSON_THROW_ON_ERROR);
} catch (\EggO\Payments\Problem $failure) {
    http_response_code($failure->status);
    echo json_encode(['error' => $failure->reason]);
} catch (Throwable $failure) {
    $reference = bin2hex(random_bytes(8));
    error_log('EggO billing [' . $reference . '] ' . get_class($failure));
    http_response_code(503);
    echo json_encode(['error' => 'billing_unavailable', 'reference' => $reference]);
}
