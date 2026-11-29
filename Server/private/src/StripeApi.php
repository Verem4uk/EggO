<?php
declare(strict_types=1);

namespace EggO\Payments;

use Stripe\StripeClient;

final class StripeApi implements StripeGateway
{
    private readonly StripeClient $client;

    public function __construct(#[\SensitiveParameter] string $secret)
    {
        // First implementation is deliberately sandbox-only.
        if (!preg_match('/^(sk|rk)_test_[A-Za-z0-9]+$/D', $secret)) { throw new Problem(503, 'sandbox_key_required'); }
        $this->client = new StripeClient($secret);
        $http = new \Stripe\HttpClient\CurlClient();
        $http->setConnectTimeout(5);
        $http->setTimeout(20);
        \Stripe\ApiRequestor::setHttpClient($http);
    }

    public function product(string $id): array
    {
        return $this->client->products->retrieve($id, ['expand' => ['default_price']])->toArray();
    }

    public function createCustomer(string $uid, string $project, string $idempotencyKey): string
    {
        $customer = $this->client->customers->create([
            'metadata' => ['firebase_uid' => $uid, 'firebase_project' => $project, 'environment' => 'sandbox'],
        ], ['idempotency_key' => $idempotencyKey]);
        if ($customer->livemode !== false || !is_string($customer->id)) { throw new Problem(502, 'invalid_stripe_response'); }
        return $customer->id;
    }

    public function createSession(array $parameters, string $idempotencyKey): array
    {
        return $this->client->checkout->sessions->create($parameters, ['idempotency_key' => $idempotencyKey])->toArray();
    }

    public function retrieveSession(string $id): array
    {
        return $this->client->checkout->sessions->retrieve($id)->toArray();
    }

    public function expireSession(string $id): array
    {
        return $this->client->checkout->sessions->expire($id)->toArray();
    }
}
