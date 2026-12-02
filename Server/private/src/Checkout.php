<?php
declare(strict_types=1);

namespace EggO\Payments;

final class Checkout
{
    private readonly string $environment;
    public function __construct(
        private readonly array $catalogue,
        private readonly array $config,
        private readonly StripeGateway $stripe,
        private readonly JsonFiles $files,
        private readonly ?\Closure $guard = null,
        private readonly ?\Closure $welcome = null,
        private readonly ?\Closure $coupon = null,
    ) {
        $this->environment = PaymentEnvironment::config($config);
        if (($catalogue['environment'] ?? '') !== $this->environment || ($catalogue['currency'] ?? '') !== 'pln') {
            throw new Problem(503, $this->environment . '_catalogue_required');
        }
        foreach (['successUrl', 'cancelUrl'] as $key) {
            $url = $config[$key] ?? '';
            if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !parse_url($url, PHP_URL_HOST) ||
                parse_url($url, PHP_URL_USER) !== null || str_contains($url, '#')) {
                throw new Problem(503, 'invalid_return_url');
            }
        }
    }

    public function create(string $uid, array $input): array
    {
        return $this->files->locked('buyer-' . hash('sha256', $uid), fn() => $this->createLocked($uid, $input));
    }

    private function createLocked(string $uid, array $input): array
    {
        if ($uid === '' || strlen($uid) > 128) { throw new Problem(401, 'invalid_identity'); }
        if (array_diff(array_keys($input), ['offer', 'level', 'requestId', 'locale', 'analytics', 'expectedAmountMinor', 'environment'])) { throw new Problem(422, 'unknown_fields'); }
        if (($input['environment'] ?? ($this->environment === 'sandbox' ? 'sandbox' : null)) !== $this->environment)
            throw new Problem(409, 'environment_mismatch');
        $expectedAmount = $input['expectedAmountMinor'] ?? null;
        if ($expectedAmount !== null && (!is_int($expectedAmount) || $expectedAmount <= 0)) throw new Problem(422, 'invalid_expected_amount');
        $analytics = AnalyticsContext::parse($input['analytics'] ?? null);
        $offer = $input['offer'] ?? null;
        $requestId = $input['requestId'] ?? null;
        if (!is_string($offer) || !isset($this->catalogue['offers'][$offer])) { throw new Problem(422, 'invalid_offer'); }
        if (!is_string($requestId) || !preg_match('/^[a-zA-Z0-9_-]{16,100}$/D', $requestId)) { throw new Problem(422, 'invalid_request_id'); }
        $selected = $this->catalogue['offers'][$offer];
        $level = $input['level'] ?? null;
        if ($offer === 'level_24h') {
            if (!is_int($level) || !in_array($level, $selected['allowedLevels'], true)) { throw new Problem(422, 'invalid_level'); }
        } elseif ($level !== null) { throw new Problem(422, 'unexpected_level'); }
        $locale = $input['locale'] ?? 'auto';
        if (!in_array($locale, ['auto', 'en', 'pl', 'ru'], true)) { throw new Problem(422, 'invalid_locale'); }

        $orderId = hash('sha256', $this->config['firebaseProjectId'] . ':' . $this->environment . ':' . $uid . ':' . $requestId);
        $key = 'checkout-' . $orderId;
        return $this->files->locked($key, function () use ($key, $orderId, $uid, $offer, $level, $selected, $locale, $analytics, $expectedAmount): array {
            $existing = $this->files->read($key);
            if ($existing !== null) {
                if ($existing['offer'] !== $offer || $existing['level'] !== $level || $existing['locale'] !== $locale) {
                    throw new Problem(409, 'request_id_reused');
                }
                if ($existing['expiresAt'] <= time()) { throw new Problem(409, 'checkout_expired'); }
                if ($expectedAmount !== null && $expectedAmount !== ($existing['amountMinor'] ?? $selected['amountMinor'])) throw new Problem(409, 'offer_changed');
                if (isset($existing['response'])) { return $existing['response']; }
                $parameters = $existing['parameters'];
                $priceId = $existing['priceId'];
            } else {
            $priceId = $this->validatedPrice($selected);
            $customerKey = 'customer-' . hash('sha256', $this->config['firebaseProjectId'] . ':' . $this->environment . ':' . $uid);
            $customerId = $this->files->locked($customerKey, function () use ($customerKey, $uid): string {
                $customer = $this->files->read($customerKey);
                if ($customer !== null) { return $customer['id']; }
                $id = $this->stripe->createCustomer($uid, $this->config['firebaseProjectId'], $customerKey);
                $this->files->write($customerKey, ['id' => $id]);
                return $id;
            });
            if ($this->guard !== null) { ($this->guard)($uid, $offer, $level, $customerId); }
            $promotion = $this->welcome ? ($this->welcome)($uid, $customerId) : ['eligible'=>false];
            $discounted = ($promotion['eligible'] ?? false) === true;
            if ($expectedAmount !== null && $expectedAmount !== ($discounted ? intdiv($selected['amountMinor'], 2) : $selected['amountMinor'])) throw new Problem(409, 'offer_changed');
            $discountId = $discounted && $this->coupon ? ($this->coupon)() : null;
            if ($discounted && !$discountId) throw new Problem(503, 'welcome_coupon_required');
            $metadata = ['firebase_uid' => $uid, 'firebase_project' => $this->config['firebaseProjectId'],
                'environment' => $this->environment, 'offer' => $offer, 'order_id' => $orderId];
            if ($level !== null) {
                $metadata['level'] = (string)$level;
                $metadata['access_duration_hours'] = (string)$selected['accessDurationHours'];
            }
            $expiresAt = time() + 3600;
            $parameters = [
                'mode' => $selected['checkoutMode'],
                'customer' => $customerId,
                'client_reference_id' => $uid,
                'line_items' => [['price' => $priceId, 'quantity' => 1]],
                'metadata' => $metadata,
                'locale' => $locale,
                'success_url' => $this->returnUrl($this->config['successUrl'], $orderId, $locale),
                'cancel_url' => $this->returnUrl($this->config['cancelUrl'], $orderId, $locale),
                'expires_at' => $expiresAt,
                'allowed_payment_method_types' => ['card'],
                'allow_promotion_codes' => false,
                'adaptive_pricing' => ['enabled' => false],
                'automatic_tax' => ['enabled' => false],
            ];
            if ($discountId) {
                unset($parameters['allow_promotion_codes']);
                $parameters['discounts'] = [['coupon'=>$discountId]];
            }
            $parameters[$selected['checkoutMode'] === 'subscription' ? 'subscription_data' : 'payment_intent_data'] = ['metadata' => $metadata];
            // Persist exact Stripe parameters before making the request. If a
            // network response is lost, retrying must reuse expires_at as well
            // as the Stripe idempotency key, rather than changing the request.
            $existing = ['uid' => $uid, 'offer' => $offer, 'level' => $level, 'locale' => $locale,
                'priceId' => $priceId, 'expiresAt' => $expiresAt, 'parameters' => $parameters, 'analytics' => $analytics,
                'baseAmountMinor'=>$selected['amountMinor'], 'amountMinor'=>$discounted ? intdiv($selected['amountMinor'], 2) : $selected['amountMinor'],
                'welcomeDiscount'=>$discounted];
            $this->files->write($key, $existing);
            }
            $session = $this->stripe->createSession($parameters, 'checkout-' . $orderId);
            $url = $session['url'] ?? '';
            if (($session['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment) || !is_string($session['id'] ?? null) ||
                !str_starts_with($session['id'], $this->environment === 'live' ? 'cs_live_' : 'cs_test_') || !is_string($url) ||
                parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'checkout.stripe.com' ||
                parse_url($url, PHP_URL_USER) !== null || !is_int($session['expires_at'] ?? null)) {
                throw new Problem(502, 'invalid_stripe_response');
            }
            $response = ['checkoutUrl' => $url, 'checkoutSessionId' => $session['id'], 'environment' => $this->environment];
            // This is a pending checkout, NOT a purchase or proof of payment.
            $existing['expiresAt'] = $session['expires_at'];
            $existing['response'] = $response;
            $this->files->write($key, $existing);
            return $response;
        });
    }

    private function validatedPrice(array $expected): string
    {
        $product = $this->stripe->product($expected['productId']);
        $price = $product['default_price'] ?? null;
        if (($product['id'] ?? '') !== $expected['productId'] || ($product['active'] ?? false) !== true ||
            ($product['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment) || !is_array($price) ||
            !is_string($price['id'] ?? null) || !str_starts_with($price['id'], 'price_') ||
            ($price['product'] ?? '') !== $expected['productId'] || ($price['active'] ?? false) !== true ||
            ($price['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment) || ($price['currency'] ?? '') !== 'pln' ||
            ($price['unit_amount'] ?? null) !== $expected['amountMinor']) {
            throw new Problem(503, 'catalogue_mismatch');
        }
        if ($expected['checkoutMode'] === 'subscription') {
            if (($price['type'] ?? '') !== 'recurring' || ($price['recurring']['interval'] ?? '') !== $expected['recurringInterval'] ||
                ($price['recurring']['interval_count'] ?? null) !== 1 ||
                ($price['recurring']['usage_type'] ?? '') !== 'licensed') {
                throw new Problem(503, 'catalogue_mismatch');
            }
        } elseif (($price['type'] ?? '') !== 'one_time' || ($price['recurring'] ?? null) !== null) {
            throw new Problem(503, 'catalogue_mismatch');
        }
        if (($price['billing_scheme'] ?? '') !== 'per_unit' || ($price['transform_quantity'] ?? null) !== null) {
            throw new Problem(503, 'catalogue_mismatch');
        }
        return $price['id'];
    }

    private function returnUrl(string $base, string $orderId, string $locale): string
    {
        return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query(['eggo_order' => $orderId, 'eggo_lang' => $locale]);
    }
}
