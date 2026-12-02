<?php
declare(strict_types=1);

use EggO\Payments\Checkout;
use EggO\Payments\FirebaseTokens;
use EggO\Payments\GoogleCertificates;
use EggO\Payments\JsonFiles;
use EggO\Payments\Problem;
use EggO\Payments\StripeApi;

require __DIR__ . '/vendor/autoload.php';

return static function (string $purpose = 'checkout'): array {
    if (PHP_VERSION_ID < 80500 || !extension_loaded('curl') || !extension_loaded('mbstring') || !extension_loaded('openssl')) {
        throw new Problem(503, 'php_requirements_not_met');
    }
    if (!is_file(__DIR__ . '/config.php')) { throw new Problem(503, 'payment_configuration_required'); }
    $config = require __DIR__ . '/config.php';
    if (!is_array($config)) { throw new Problem(503, 'invalid_configuration'); }
    $environment = \EggO\Payments\PaymentEnvironment::config($config);
    if ($purpose === 'webhook' && ($config['webhookEnabled'] ?? false) !== true) { throw new Problem(503, 'webhook_not_enabled'); }
    if ($purpose !== 'webhook' && ($config['checkoutEnabled'] ?? false) !== true) { throw new Problem(503, 'checkout_not_enabled'); }
    if (!is_string($config['firebaseProjectId'] ?? null) ||
        !preg_match('/^[a-z][a-z0-9-]{4,62}$/D', $config['firebaseProjectId']) ||
        !is_array($config['allowedOrigins'] ?? null) || !$config['allowedOrigins']) {
        throw new Problem(503, 'invalid_configuration');
    }
    $root = realpath(__DIR__);
    $data = $config['dataDirectory'] ?? '';
    // Configuration and transient files must all stay in this private tree.
    if (!is_string($data) || !str_starts_with(str_replace('\\', '/', $data), str_replace('\\', '/', $root) . '/') ||
        str_contains($data, '..') || basename(str_replace('\\', '/', $data)) !== $environment) { throw new Problem(503, 'invalid_private_storage'); }
    $catalogueContents = file_get_contents($config['cataloguePath']);
    if ($catalogueContents === false) { throw new Problem(503, 'catalogue_missing'); }
    $catalogue = json_decode($catalogueContents, true, 32, JSON_THROW_ON_ERROR);
    $files = new JsonFiles($data);
    $certificates = new GoogleCertificates($files);
    $accountPath = realpath($config['firebaseServiceAccountPath'] ?? __DIR__ . '/firebase-service-account.json');
    if (!$accountPath || !str_starts_with(str_replace('\\', '/', $accountPath), str_replace('\\', '/', $root) . '/')) {
        throw new Problem(503, 'private_service_account_required');
    }
    $ledger = new \EggO\Payments\FirestoreLedger($config['firebaseProjectId'],
        new \EggO\Payments\GoogleAccessToken($accountPath, $config['firebaseProjectId'], $files), $environment);
    $purchases = new \EggO\Payments\StripePurchases($config['stripeSecretKey'], $config['firebaseProjectId'], $files, $environment);
    $billing = new \EggO\Payments\Billing($config, $files, $ledger);
    $registration = new \EggO\Payments\FirebaseRegistration($config['firebaseProjectId'],
        new \EggO\Payments\GoogleAccessToken($accountPath, $config['firebaseProjectId'], $files,
            'https://www.googleapis.com/auth/cloud-platform'), $files);
    $welcome = new \EggO\Payments\WelcomeOffer($registration->createdAt(...), $billing->hasPaid(...));
    $stripe = new StripeApi($config['stripeSecretKey'], $environment);
    // Analytics configuration/storage must not be a dependency of Checkout or
    // access fulfillment. Initialize reporting only AFTER the ledger commit.
    $reportRevenue = static function (array $record) use ($data, $environment): void {
        $analyticsConfig = is_file(__DIR__ . '/analytics-config.php') ? require __DIR__ . '/analytics-config.php' : ['enabled' => false];
        (new \EggO\Payments\AnalyticsOutbox($data . '/analytics', $analyticsConfig, $environment))->record($record);
    };
    return [
        'config' => $config,
        'environment' => $environment,
        'files' => $files,
        'identity' => new FirebaseTokens($config['firebaseProjectId'], $certificates->forKey(...)),
        'ledger' => $ledger,
        'billing' => $billing,
        'welcome' => $welcome,
        'checkoutStatus' => new \EggO\Payments\CheckoutStatus($files, $ledger, $stripe->retrieveSession(...), $stripe->expireSession(...), $purchases->snapshot(...), $environment),
        'webhook' => new \EggO\Payments\Webhook($files, $ledger, $purchases->identity(...), $purchases->snapshot(...), $reportRevenue, $environment),
        'checkout' => new Checkout($catalogue, $config, $stripe, $files, $billing->guard(...),
            $welcome->quote(...), $billing->welcomeCoupon(...)),
    ];
};
