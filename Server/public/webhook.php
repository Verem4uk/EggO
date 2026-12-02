<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); header('Allow: POST'); exit; }
    $root = realpath(getenv('EGGO_PAYMENT_ROOT') ?: dirname(__DIR__, 3) . '/payment-services/eggo');
    $public = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (!$root || !$public || str_starts_with(strtolower(str_replace('\\', '/', $root)) . '/', strtolower(str_replace('\\', '/', $public)) . '/')) {
        throw new RuntimeException('private_application_missing');
    }
    $bootstrap = require $root . '/bootstrap.php';
    $app = $bootstrap('webhook');
    $body = file_get_contents('php://input', false, null, 0, 1048577);
    $event = \EggO\Payments\Webhook::verify($body === false ? '' : $body,
        $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '', $app['config']['stripeWebhookSecret'] ?? '', $app['environment']);
    $app['webhook']->handle($event);
    echo '{"received":true}';
} catch (\EggO\Payments\Problem $failure) {
    // Lock contention must trigger Stripe's automatic retry, not a permanent 4xx.
    http_response_code($failure->status === 409 ? 503 : $failure->status);
    echo json_encode(['error' => $failure->reason]);
} catch (Throwable $failure) {
    $reference = bin2hex(random_bytes(8));
    error_log('EggO webhook [' . $reference . '] ' . get_class($failure));
    http_response_code(503);
    echo json_encode(['error' => 'webhook_unavailable', 'reference' => $reference]);
}
