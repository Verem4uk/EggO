<?php
declare(strict_types=1);
namespace EggO\Payments;

final class Webhook
{
    public const EVENTS = ['checkout.session.completed', 'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed', 'invoice.paid', 'invoice.payment_failed', 'invoice.voided',
        'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted',
        'customer.subscription.paused', 'customer.subscription.resumed',
        'charge.refunded', 'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed'];
    public function __construct(private readonly JsonFiles $files, private readonly PaymentLedger $ledger,
        private readonly \Closure $identify, private readonly \Closure $snapshot,
        private readonly ?\Closure $afterCommit = null, private readonly string $environment = 'sandbox') {PaymentEnvironment::check($environment);}
    public static function verify(string $body, string $signature, #[\SensitiveParameter] string $secret, string $environment = 'sandbox'): array
    {
        if (strlen($body) > 1048576) { throw new Problem(413, 'request_too_large'); }
        if (!str_starts_with($secret, 'whsec_')) { throw new Problem(503, 'webhook_configuration_required'); }
        try { $event = \Stripe\Webhook::constructEvent($body, $signature, $secret, 300)->toArray(); }
        catch (\UnexpectedValueException|\Stripe\Exception\SignatureVerificationException) { throw new Problem(400, 'invalid_webhook_signature'); }
        if (($event['livemode'] ?? null) !== PaymentEnvironment::isLive($environment) || !is_string($event['id'] ?? null) ||
            !preg_match('/^evt_[A-Za-z0-9_]+$/D', $event['id'])) { throw new Problem(400, $environment . '_event_required'); }
        return $event;
    }
    public function handle(array $event): void
    {
        if (($event['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment)) { throw new Problem(400, $this->environment . '_event_required'); }
        if (!in_array($event['type'] ?? '', self::EVENTS, true)) { return; }
        $target = ($this->identify)($event);
        if ($target === null) { return; }
        // Serialize the fresh Stripe read as well as the ledger commit, so old
        // concurrent snapshots cannot overwrite a refund or renewed period.
        $this->files->locked('sync-' . hash('sha256', $target['kind'] . ':' . $target['id']), function () use ($target, $event): void {
            $record = ($this->snapshot)($target);
            if ($record === null) { return; }
            $this->ledger->apply($event['id'], $record['uid'], $record['purchaseId'], $record['purchase']);
            if ($this->afterCommit !== null) {
                try { ($this->afterCommit)($record); }
                catch (\Throwable $failure) { error_log('EggO analytics deferred: ' . get_class($failure)); }
            }
        });
    }
}
