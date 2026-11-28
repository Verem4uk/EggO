<?php
declare(strict_types=1);
require __DIR__ . '/../private/vendor/autoload.php';
try {
    $path = __DIR__ . '/../private/config.php';
    $config = require $path;
    if (($config['checkoutEnabled'] ?? false) !== false || !preg_match('/^sk_test_[A-Za-z0-9]+$/D', $config['stripeSecretKey'])) {
        throw new \EggO\Payments\Problem(503, 'disabled_sandbox_required');
    }
    $stripe = new \Stripe\StripeClient($config['stripeSecretKey']);
    $url = 'https://verlema.life/EggO/api/webhook.php';
    if (!empty($config['stripeWebhookEndpointId'])) {
        $endpoint = $stripe->webhookEndpoints->retrieve($config['stripeWebhookEndpointId']);
        if ($endpoint->url !== $url || $endpoint->livemode !== false || empty($config['stripeWebhookSecret'])) {
            throw new \EggO\Payments\Problem(503, 'webhook_binding_mismatch');
        }
    } else {
        foreach ($stripe->webhookEndpoints->all(['limit' => 100])->autoPagingIterator() as $existing) {
            if ($existing->url === $url) { throw new \EggO\Payments\Problem(409, 'existing_webhook_secret_required'); }
        }
        $endpoint = $stripe->webhookEndpoints->create([
            'url' => $url, 'enabled_events' => \EggO\Payments\Webhook::EVENTS,
            'api_version' => \Stripe\Stripe::getApiVersion(),
            'description' => 'EggO sandbox purchase and subscription access',
            'metadata' => ['application' => 'eggo', 'environment' => 'sandbox', 'firebase_project' => $config['firebaseProjectId']],
        ], ['idempotency_key' => 'eggo-sandbox-webhook-v1']);
        if ($endpoint->livemode !== false || !str_starts_with($endpoint->secret ?? '', 'whsec_')) { throw new RuntimeException('Invalid webhook'); }
        $config['stripeWebhookEndpointId'] = $endpoint->id;
        $config['stripeWebhookSecret'] = $endpoint->secret;
        if (file_put_contents($path, "<?php\ndeclare(strict_types=1);\nreturn " . var_export($config, true) . ";\n", LOCK_EX) === false) {
            throw new RuntimeException('Cannot save local webhook secret');
        }
    }
    $directory = __DIR__ . '/../private/var/deploy';
    if (!is_dir($directory)) { mkdir($directory, 0700, true); }
    $enable = ($argv[1] ?? '') === '--enable-checkout';
    $overrides = ['checkoutEnabled' => $enable, 'webhookEnabled' => true, 'stripeSecretKey' => $config['stripeSecretKey'],
        'stripeWebhookSecret' => $config['stripeWebhookSecret']];
    file_put_contents($directory . '/config.php', "<?php\ndeclare(strict_types=1);\nreturn array_replace(require __DIR__ . '/config.example.php', " . var_export($overrides, true) . ");\n", LOCK_EX);
    chmod($directory . '/config.php', 0600);
    echo 'PASS: sandbox webhook registered; secret saved only in ignored private files. Prepared sandbox Checkout: ' . ($enable ? 'enabled' : 'disabled') . ".\n";
} catch (\EggO\Payments\Problem $error) {
    fwrite(STDERR, 'Webhook setup failed: ' . $error->reason . ".\n"); exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Webhook setup failed (' . get_class($error) . ").\n"); exit(1);
}
