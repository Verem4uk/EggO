<?php
declare(strict_types=1);
namespace EggO\Payments;

/** Eligibility is derived from Firebase Auth and Stripe, never browser timestamps. */
final class WelcomeOffer
{
    public function __construct(private readonly \Closure $registeredAt, private readonly \Closure $hasPaid,
        private readonly ?\Closure $clock = null) {}

    public function quote(string $uid, string $customer = ''): array
    {
        $now = $this->clock ? ($this->clock)() : time();
        $created = ($this->registeredAt)($uid);
        // Auth and shared-host clocks can differ by a few seconds on a fresh sign-in.
        if (!is_int($created) || $created <= 0 || $created > $now + 60) throw new Problem(503, 'registration_date_unavailable');
        $expires = $created + 7 * 86400;
        $eligible = $now < $expires && !($this->hasPaid)($uid, $customer);
        return ['eligible' => $eligible, 'percentOff' => $eligible ? 50 : 0,
            'expiresAt' => $expires, 'serverTime' => $now];
    }
}
