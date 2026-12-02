<?php
declare(strict_types=1);
namespace EggO\Payments;

final class Billing
{
    private readonly string $environment;
    private readonly \Stripe\StripeClient $stripe;
    public function __construct(private readonly array $config, private readonly JsonFiles $files,
        private readonly PaymentLedger $ledger)
    {
        $this->environment = PaymentEnvironment::config($config);
        PaymentEnvironment::key($config['stripeSecretKey'], $this->environment);
        $this->stripe = new \Stripe\StripeClient($config['stripeSecretKey']);
    }
    public function guard(string $uid, string $offer, ?int $level, string $customer): void
    {
        $access = $this->ledger->access($uid);
        if ($access['permanent'] || ($access['subscriptionExpiresAt'] > time()) ||
            ($offer === 'level_24h' && ($access['levelExpiresAt'][$level] ?? 0) > time())) {
            throw new Problem(409, 'access_already_owned');
        }
        // Stripe is checked as well: the purchase webhook may still be in transit.
        foreach ($this->stripe->subscriptions->all(['customer' => $customer, 'status' => 'all', 'limit' => 100])->autoPagingIterator() as $subscription) {
            if (($subscription->metadata['firebase_project'] ?? '') === $this->config['firebaseProjectId'] &&
                ($subscription->metadata['environment'] ?? '') === $this->environment &&
                !in_array($subscription->status, ['canceled', 'incomplete_expired'], true)) {
                if (in_array($offer, ['subscription', 'annual'], true)) { throw new Problem(409, 'subscription_already_exists'); }
                if ($offer === 'permanent' && !$subscription->cancel_at_period_end) {
                    throw new Problem(409, 'cancel_renewal_before_permanent');
                }
            }
        }
        // An abandoned/open Checkout must be completed or expire before opening
        // another purchase. Prevent parallel tabs from creating two subscriptions.
        foreach ($this->stripe->checkout->sessions->all(['customer' => $customer, 'status' => 'open', 'limit' => 100])->autoPagingIterator() as $session) {
            if (($session->metadata['firebase_project'] ?? '') === $this->config['firebaseProjectId'] &&
                ($session->metadata['environment'] ?? '') === $this->environment) { throw new Problem(409, 'checkout_already_open'); }
        }
    }
    public function hasPaid(string $uid, string $customer = ''): bool
    {
        if ($customer === '') {
            $saved = $this->files->read('customer-' . hash('sha256', $this->config['firebaseProjectId'] . ':' . $this->environment . ':' . $uid));
            if (!$saved) return false;
            $customer = $saved['id'];
        }
        foreach ($this->stripe->checkout->sessions->all(['customer'=>$customer, 'status'=>'complete', 'limit'=>100])->autoPagingIterator() as $session) {
            if (($session->metadata['firebase_project'] ?? '') === $this->config['firebaseProjectId'] &&
                ($session->metadata['environment'] ?? '') === $this->environment &&
                ($session->metadata['firebase_uid'] ?? '') === $uid && $session->payment_status === 'paid') return true;
        }
        return false;
    }
    public function welcomeCoupon(): string
    {
        return $this->files->locked('welcome-coupon-v1', function (): string {
            $id = 'eggo-welcome-50-once-v1';
            try { $coupon = $this->stripe->coupons->retrieve($id); }
            catch (\Stripe\Exception\InvalidRequestException $e) {
                if ($e->getStripeCode() !== 'resource_missing') throw $e;
                $coupon = $this->stripe->coupons->create(['id'=>$id, 'name'=>'EggO · Welcome 50%',
                    'percent_off'=>50, 'duration'=>'once'], ['idempotency_key'=>$id]);
            }
            if ($coupon->percent_off != 50 || $coupon->duration !== 'once' || !$coupon->valid || $coupon->livemode !== PaymentEnvironment::isLive($this->environment)) {
                throw new Problem(503, 'welcome_coupon_mismatch');
            }
            return $id;
        });
    }
    public function portal(string $uid): array
    {
        $record = $this->files->read('customer-' . hash('sha256', $this->config['firebaseProjectId'] . ':' . $this->environment . ':' . $uid));
        if (!$record) { throw new Problem(404, 'billing_account_missing'); }
        $configuration = $this->files->locked('portal-config', function (): string {
            $saved = $this->files->read('portal-config');
            if ($saved) { return $saved['id']; }
            $configuration = $this->stripe->billingPortal->configurations->create([
                'business_profile' => ['headline' => 'EggO'],
                'features' => ['subscription_cancel' => ['enabled' => true, 'mode' => 'at_period_end'],
                    'payment_method_update' => ['enabled' => true], 'invoice_history' => ['enabled' => true]],
            ], ['idempotency_key' => 'eggo-' . $this->environment . '-portal-v1']);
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
        return ['portalUrl' => $session->url, 'environment' => $this->environment];
    }
}
