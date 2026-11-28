<?php
declare(strict_types=1);

namespace EggO\Payments;

interface StripeGateway
{
    public function product(string $id): array;
    public function createCustomer(string $uid, string $project, string $idempotencyKey): string;
    public function createSession(array $parameters, string $idempotencyKey): array;
}
