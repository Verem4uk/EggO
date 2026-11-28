<?php
declare(strict_types=1);
namespace EggO\Payments;

final class Billing
{
    private readonly \Stripe\StripeClient $stripe;
    public function __construct(private readonly array $config, private readonly JsonFiles $files,
        private readonly PaymentLedger $ledger)
    {
        if (!preg_match('/^(sk|rk)_test_[A-Za-z0-9]+$/D', $config['stripeSecretKey'])) { throw new Problem(503, 'sandbox_key_required'); }
        $this->stripe = new \Stripe\StripeClient($config['stripeSecretKey']);
    }
    public function guard(string $uid, string $offer, ?int $level, string $customer): void
    {
        $access = $this->ledger->access($uid);
        if ($access['permanent'] || ($offer !== 'permanent' && $access['subscriptionExpiresAt'] > time()) ||
            ($offer === 'level_24h' && ($access['levelExpiresAt'][$level] ?? 0) > time())) {
            throw new Problem(409, 'access_already_owned');
        }
        // Stripe is checked as well: the purchase webhook may still be in transit.
        foreach ($this->stripe->subscriptions->all(['customer' => $customer, 'status' => 'all', 'limit' => 100])->autoPagingIterator() as $subscription) {
            if (($subscription->metadata['firebase_project'] ?? '') === $this->config['firebaseProjectId'] &&
                ($subscription->metadata['environment'] ?? '') === 'sandbox' &&
                !in_array($subscription->status, ['canceled', 'incomplete_expired'], true)) {
                if ($offer === 'subscription') { throw new Problem(409, 'subscription_already_exists'); }
                if ($offer === 'permanent' && !$subscription->cancel_at_period_end) {
                    throw new Problem(409, 'cancel_renewal_before_permanent');
                }
            }
        }
        // An abandoned/open Checkout must be completed or expire before opening
        // another purchase. Prevent parallel tabs from creating two subscriptions.
        foreach ($this->stripe->checkout->sessions->all(['customer' => $customer, 'status' => 'open', 'limit' => 100])->autoPagingIterator() as $session) {
            if (($session->metadata['firebase_project'] ?? '') === $this->config['firebaseProjectId'] &&
                ($session->metadata['environment'] ?? '') === 'sandbox') { throw new Problem(409, 'checkout_already_open'); }
        }
    }
    public function portal(string $uid): array
    {
        $record = $this->files->read('customer-' . hash('sha256', $this->config['firebaseProjectId'] . ':sandbox:' . $uid));
        if (!$record) { throw new Problem(404, 'billing_account_missing'); }
        $configuration = $this->files->locked('portal-config', function (): string {
            $saved = $this->files->read('portal-config');
            if ($saved) { return $saved['id']; }
            $configuration = $this->stripe->billingPortal->configurations->create([
                'business_profile' => ['headline' => 'EggO'],
                'features' => ['subscription_cancel' => ['enabled' => true, 'mode' => 'at_period_end'],
                    'payment_method_update' => ['enabled' => true], 'invoice_history' => ['enabled' => true]],
            ], ['idempotency_key' => 'eggo-sandbox-portal-v1']);
            $this->files->write('portal-config', ['id' => $configuration->id]);
            return $configuration->id;
        });
        $return = $this->config['portalReturnUrl'] ?? 'https://verlema.life/EggO/';
        if (!in_array($return, ['https://verlema.life/EggO/', 'https://www.verlema.life/EggO/'], true)) {
            throw new Problem(503, 'invalid_return_url');
        }
        $session = $this->stripe->billingPortal->sessions->create([
            'customer' => $record['id'], 'configuration' => $configuration, 'return_url' => $return]);
        if (parse_url($session->url, PHP_URL_HOST) !== 'billing.stripe.com' || parse_url($session->url, PHP_URL_SCHEME) !== 'https') {
            throw new Problem(502, 'invalid_stripe_response');
        }
        return ['portalUrl' => $session->url, 'environment' => 'sandbox'];
    }
}
