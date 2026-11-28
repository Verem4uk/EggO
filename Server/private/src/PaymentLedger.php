<?php
declare(strict_types=1);
namespace EggO\Payments;

interface PaymentLedger
{
    /** Atomically store purchase, rebuilt access, and event receipt. */
    public function apply(string $eventId, string $uid, string $purchaseId, array $purchase): void;
    public function access(string $uid): array;
}
