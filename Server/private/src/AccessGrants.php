<?php
declare(strict_types=1);
namespace EggO\Payments;

/** Rebuild access from independently revocable purchases. Times are Unix seconds. */
final class AccessGrants
{
    public static function aggregate(array $purchases, string $environment = 'sandbox'): array
    {
        PaymentEnvironment::check($environment);
        $access = ['environment' => $environment, 'permanent' => false, 'subscriptionExpiresAt' => 0,
            'levelExpiresAt' => array_fill_keys(range(3, 7), 0)];
        foreach ($purchases as $purchase) {
            if (($purchase['environment'] ?? '') !== $environment || ($purchase['revoked'] ?? true)) { continue; }
            if ($purchase['offer'] === 'permanent') { $access['permanent'] = true; }
            elseif (in_array($purchase['offer'], ['subscription', 'annual'], true)) {
                $access['subscriptionExpiresAt'] = max($access['subscriptionExpiresAt'], $purchase['expiresAt']);
            } elseif ($purchase['offer'] === 'level_24h' && isset($access['levelExpiresAt'][$purchase['level']])) {
                $level = $purchase['level'];
                $access['levelExpiresAt'][$level] = max($access['levelExpiresAt'][$level], $purchase['expiresAt']);
            }
        }
        return $access;
    }
}
