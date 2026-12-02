<?php
declare(strict_types=1);
namespace EggO\Payments;

/** Return URLs are hints only. Confirm ownership, current Stripe state and fulfillment. */
final class CheckoutStatus
{
    public function __construct(private readonly JsonFiles $files, private readonly PaymentLedger $ledger,
        private readonly \Closure $retrieve, private readonly \Closure $expire,
        private readonly \Closure $snapshot, private readonly string $environment = 'sandbox') {PaymentEnvironment::check($environment);}

    public function read(string $uid, array $input): array
    {
        if (array_diff(array_keys($input), ['orderId', 'sessionId', 'cancel']) ||
            !is_bool($input['cancel'] ?? false)) { throw new Problem(422, 'invalid_return_request'); }
        $orderId = $input['orderId'] ?? '';
        $sessionId = $input['sessionId'] ?? '';
        if ($orderId !== '' && (!is_string($orderId) || !preg_match('/^[a-f0-9]{64}$/D', $orderId))) {
            throw new Problem(422, 'invalid_return_request');
        }
        if ($sessionId !== '' && (!is_string($sessionId) || !preg_match('/^cs_' . ($this->environment === 'live' ? 'live' : 'test') . '_[A-Za-z0-9_]{1,240}$/D', $sessionId))) {
            throw new Problem(422, 'invalid_return_request');
        }
        // Compatibility with sessions created before order IDs were added to return URLs.
        $session = null;
        if ($orderId === '' && $sessionId !== '') {
            $session = ($this->retrieve)($sessionId);
            $orderId = $session['metadata']['order_id'] ?? '';
        }
        if (!is_string($orderId) || !preg_match('/^[a-f0-9]{64}$/D', $orderId)) {
            throw new Problem(404, 'checkout_not_found');
        }
        $order = $this->files->read('checkout-' . $orderId);
        if (!$order || $order['uid'] !== $uid || empty($order['response']['checkoutSessionId'])) {
            throw new Problem(404, 'checkout_not_found');
        }
        $expectedId = $order['response']['checkoutSessionId'];
        if ($sessionId !== '' && $sessionId !== $expectedId) { throw new Problem(404, 'checkout_not_found'); }
        $session ??= ($this->retrieve)($expectedId);
        if (($session['id'] ?? '') !== $expectedId || ($session['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment) ||
            ($session['metadata']['firebase_uid'] ?? '') !== $uid ||
            ($session['metadata']['order_id'] ?? '') !== $orderId ||
            ($session['customer'] ?? '') !== $order['parameters']['customer']) {
            throw new Problem(404, 'checkout_not_found');
        }
        if (($input['cancel'] ?? false) && ($session['status'] ?? '') === 'open') {
            // Expire only an unpaid, open session. A concurrent payment wins the race.
            try { $session = ($this->expire)($expectedId); }
            catch (\Stripe\Exception\InvalidRequestException) { $session = ($this->retrieve)($expectedId); }
        }
        $result = ['environment' => $this->environment, 'sessionId' => $expectedId, 'offer' => $order['offer'], 'level' => $order['level'],
            'locale' => $order['locale'], 'state' => 'pending'];
        if (($session['status'] ?? '') === 'expired') {
            $this->files->locked('checkout-' . $orderId, function () use ($orderId): void {
                $order = $this->files->read('checkout-' . $orderId);
                $order['expiresAt'] = min($order['expiresAt'], time() - 1);
                $this->files->write('checkout-' . $orderId, $order);
            });
            return [...$result, 'state' => 'cancelled'];
        }
        if (($session['status'] ?? '') !== 'complete' || ($session['payment_status'] ?? '') !== 'paid') return $result;
        $sub = $session['subscription'] ?? '';
        $target = is_string($sub) && $sub !== '' ? ['kind' => 'subscription', 'id' => $sub] : ['kind' => 'checkout', 'id' => $expectedId];
        // Same lock as webhooks. No client request grants access or emits purchase events.
        return $this->files->locked('sync-' . hash('sha256', $target['kind'] . ':' . $target['id']), function () use ($target, $uid, $result): array {
            $record = ($this->snapshot)($target);
            if (!$record || $record['uid'] !== $uid || ($record['purchase']['revoked'] ?? true)) {
                return [...$result, 'state' => 'unavailable'];
            }
            $purchase = $record['purchase'];
            if ($purchase['offer'] !== 'permanent' && $purchase['expiresAt'] <= time()) {
                return [...$result, 'state' => 'unavailable'];
            }
            $access = $this->ledger->access($uid);
            $fulfilled = match ($purchase['offer']) {
                'permanent' => ($access['permanent'] ?? false) === true,
                'subscription', 'annual' => ($access['subscriptionExpiresAt'] ?? 0) >= $purchase['expiresAt'],
                'level_24h' => ($access['levelExpiresAt'][$purchase['level']] ?? 0) >= $purchase['expiresAt'],
                default => false,
            };
            return [...$result, 'state' => $fulfilled ? 'success' : 'pending', 'expiresAt' => $purchase['expiresAt'] ?? 0];
        });
    }
}
