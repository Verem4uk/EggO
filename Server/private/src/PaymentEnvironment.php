<?php
declare(strict_types=1);
namespace EggO\Payments;

/** An explicit mode binds credentials, Stripe objects, storage and Firestore paths. */
final class PaymentEnvironment
{
    public static function check(string $environment): string
    {
        if (!in_array($environment, ['sandbox', 'live'], true)) throw new Problem(503, 'invalid_environment');
        return $environment;
    }
    public static function config(array $config): string {return self::check($config['environment'] ?? 'sandbox');}
    public static function key(#[\SensitiveParameter] string $key, string $environment): void
    {
        self::check($environment);
        if (!preg_match('/^(sk|rk)_' . ($environment === 'live' ? 'live' : 'test') . '_[A-Za-z0-9]+$/D', $key))
            throw new Problem(503, $environment === 'live' ? 'live_key_required' : 'sandbox_key_required');
    }
    public static function isLive(string $environment): bool {return self::check($environment) === 'live';}
    public static function users(string $environment): string {return self::isLive($environment) ? 'eggoUsers' : 'eggoSandboxUsers';}
    public static function events(string $environment): string {return self::isLive($environment) ? 'eggoEvents' : 'eggoSandboxEvents';}
}
