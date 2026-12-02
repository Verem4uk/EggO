<?php
declare(strict_types=1);
namespace EggO\Payments;

use Stripe\StripeClient;

/** Always retrieve current Stripe state: webhook delivery order is not authoritative. */
final class StripePurchases
{
    private readonly StripeClient $stripe;
    public function __construct(#[\SensitiveParameter] string $key, private readonly string $project,
        private readonly JsonFiles $files, private readonly string $environment = 'sandbox')
    {
        PaymentEnvironment::key($key, $environment);
        $this->stripe = new StripeClient($key);
    }
    private static function id(mixed $value): string { return is_array($value) ? ($value['id'] ?? '') : (is_string($value) ? $value : ''); }
    public function identity(array $event): ?array
    {
        $type = $event['type'];
        $object = $event['data']['object'];
        if (str_starts_with($type, 'checkout.session.')) {
            $session = $this->stripe->checkout->sessions->retrieve($object['id'])->toArray();
            if (($session['mode'] ?? '') === 'subscription' && self::id($session['subscription'] ?? null)) {
                return ['kind' => 'subscription', 'id' => self::id($session['subscription'])];
            }
            return ['kind' => 'checkout', 'id' => $object['id']];
        }
        if (str_starts_with($type, 'customer.subscription.')) {
            return ['kind' => 'subscription', 'id' => $object['id']];
        }
        if (str_starts_with($type, 'invoice.')) {
            $invoice = $this->stripe->invoices->retrieve($object['id'])->toArray();
            $id = self::id($invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? null);
            return $id ? ['kind' => 'subscription', 'id' => $id, 'invoiceId' => $invoice['id']] : null;
        }
        if ($type === 'charge.refunded' || str_starts_with($type, 'charge.dispute.')) {
            $chargeId = $type === 'charge.refunded' ? $object['id'] : self::id($object['charge'] ?? null);
            $charge = $this->stripe->charges->retrieve($chargeId)->toArray();
            $intentId = self::id($charge['payment_intent'] ?? null);
            if (!$intentId) { return null; }
            $payments = $this->stripe->invoicePayments->all(['payment' => ['type' => 'payment_intent', 'payment_intent' => $intentId], 'limit' => 1]);
            if (count($payments->data)) {
                $invoice = $this->stripe->invoices->retrieve(self::id($payments->data[0]->toArray()['invoice']))->toArray();
                $id = self::id($invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? null);
                return $id ? ['kind' => 'subscription', 'id' => $id, 'invoiceId' => $invoice['id']] : null;
            }
            $sessions = $this->stripe->checkout->sessions->all(['payment_intent' => $intentId, 'limit' => 1]);
            return count($sessions->data) ? ['kind' => 'checkout', 'id' => $sessions->data[0]->id] : null;
        }
        return null;
    }
    private function binding(array $object, string $offer): ?array
    {
        $meta = $object['metadata'] ?? [];
        // Other products (including Health++) in this Stripe account are ignored.
        if (($meta['firebase_project'] ?? '') !== $this->project || ($meta['environment'] ?? '') !== $this->environment ||
            ($meta['offer'] ?? '') !== $offer) { return null; }
        $orderId = $meta['order_id'] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/D', $orderId)) { throw new Problem(422, 'invalid_order_binding'); }
        $order = $this->files->read('checkout-' . $orderId);
        if (!$order || $order['uid'] !== ($meta['firebase_uid'] ?? '') || $order['offer'] !== $offer ||
            ($object['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment) || self::id($object['customer'] ?? null) !== $order['parameters']['customer']) {
            throw new Problem(422, 'invalid_order_binding');
        }
        return $order;
    }
    private function healthyCharge(array $charge): bool
    {
        if (($charge['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment) || ($charge['paid'] ?? false) !== true ||
            ($charge['captured'] ?? false) !== true || ($charge['currency'] ?? '') !== 'pln' ||
            ($charge['amount_refunded'] ?? 0) >= ($charge['amount'] ?? 0)) { return false; }
        if (($charge['disputed'] ?? false) === true) {
            $disputes = $this->stripe->disputes->all(['charge' => $charge['id'], 'limit' => 100]);
            if (!count($disputes->data)) { return false; }
            foreach ($disputes->data as $dispute) {
                if (!in_array($dispute->status, ['won', 'warning_closed'], true)) { return false; }
            }
        }
        return true;
    }
    public function snapshot(array $target): ?array
    {
        if ($target['kind'] === 'subscription') { return $this->subscription($target['id'], $target['invoiceId'] ?? null); }
        $session = $this->stripe->checkout->sessions->retrieve($target['id'], ['expand' => ['payment_intent.latest_charge', 'line_items']])->toArray();
        if (($session['mode'] ?? '') === 'subscription') {
            return $this->subscription(self::id($session['subscription'] ?? null));
        }
        $offer = $session['metadata']['offer'] ?? '';
        if (!in_array($offer, ['level_24h', 'permanent'], true)) { return null; }
        $order = $this->binding($session, $offer);
        if (!$order) { return null; }
        if (isset($order['response']) && $order['response']['checkoutSessionId'] !== $session['id']) {
            throw new Problem(422, 'invalid_order_binding');
        }
        $expected = $order['amountMinor'] ?? ($offer === 'level_24h' ? 1000 : 50000);
        $lines = $session['line_items']['data'] ?? [];
        if (count($lines) !== 1 || ($session['line_items']['has_more'] ?? true) ||
            self::id($lines[0]['price'] ?? null) !== $order['priceId'] || ($lines[0]['quantity'] ?? 0) !== 1 ||
            ($session['amount_total'] ?? 0) !== $expected || ($session['currency'] ?? '') !== 'pln') {
            throw new Problem(422, 'purchase_amount_mismatch');
        }
        $intent = $session['payment_intent'] ?? [];
        $charge = is_array($intent) ? ($intent['latest_charge'] ?? []) : [];
        $paid = ($session['payment_status'] ?? '') === 'paid' && ($session['status'] ?? '') === 'complete' &&
            ($intent['status'] ?? '') === 'succeeded' && is_array($charge) && $this->healthyCharge($charge) &&
            ($charge['amount'] ?? 0) === $expected;
        $paidAt = is_array($charge) ? (int)($charge['created'] ?? 0) : 0;
        $transaction = $this->transaction($charge, $session['id'], $order, $offer);
        return ['uid' => $order['uid'], 'purchaseId' => $session['id'], 'analytics' => $order['analytics'] ?? null,
            'transactions' => $transaction ? [$transaction] : [], 'purchase' => [
            'environment' => $this->environment, 'offer' => $offer, 'level' => (int)($order['level'] ?? 0),
            'stripeId' => $session['id'], 'amountMinor' => $expected, 'currency' => 'pln',
            'paidAt' => $paidAt, 'expiresAt' => $offer === 'level_24h' && $paidAt > 0 ? $paidAt + 86400 : 0,
            'revoked' => !$paid, 'updatedAt' => time(),
        ]];
    }
    private function subscription(string $id, ?string $revenueInvoiceId = null): ?array
    {
        $sub = $this->stripe->subscriptions->retrieve($id)->toArray();
        $offer = $sub['metadata']['offer'] ?? '';
        if (!in_array($offer, ['subscription', 'annual'], true)) return null;
        $order = $this->binding($sub, $offer);
        if (!$order) { return null; }
        $items = $sub['items']['data'] ?? [];
        if (count($items) !== 1 || ($items[0]['price']['id'] ?? '') !== $order['priceId'] || ($items[0]['quantity'] ?? 0) !== 1) {
            throw new Problem(422, 'subscription_product_mismatch');
        }
        $paidThrough = 0;
        $transactions = [];
        // Only still relevant periods are inspected; historical refunds cannot
        // extend current access. No latest-invoice assumption on failed renewal.
        foreach ($this->stripe->invoices->all(['subscription' => $id, 'status' => 'paid', 'limit' => 100])->autoPagingIterator() as $resource) {
            $invoice = $resource->toArray();
            $base = $order['baseAmountMinor'] ?? ($offer === 'annual' ? 50000 : 5000);
            $expected = ($invoice['billing_reason'] ?? '') === 'subscription_create' ? ($order['amountMinor'] ?? $base) : $base;
            if (($invoice['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment) || ($invoice['amount_paid'] ?? 0) !== $expected ||
                ($invoice['currency'] ?? '') !== 'pln' || !empty($invoice['paid_out_of_band']) || ($invoice['lines']['has_more'] ?? true)) { continue; }
            $lines = $invoice['lines']['data'] ?? [];
            if (count($lines) !== 1) { continue; }
            $line = $lines[0];
            $price = self::id($line['pricing']['price_details']['price'] ?? $line['price'] ?? null);
            $end = (int)($line['period']['end'] ?? 0);
            if ($price !== $order['priceId'] || ($line['quantity'] ?? 0) !== 1) { continue; }
            $needsAccess = $end > time();
            $needsRevenue = !empty($order['analytics']) && ($needsAccess || $revenueInvoiceId === $invoice['id']);
            if (!$needsAccess && !$needsRevenue) continue;
            $valid = false;
            foreach ($this->stripe->invoicePayments->all(['invoice' => $invoice['id'], 'status' => 'paid', 'limit' => 100])->autoPagingIterator() as $payment) {
                $p = $payment->toArray();
                if (($p['amount_paid'] ?? 0) !== $expected || ($p['payment']['type'] ?? '') !== 'payment_intent') { continue; }
                $intent = $this->stripe->paymentIntents->retrieve(self::id($p['payment']['payment_intent']), ['expand' => ['latest_charge']])->toArray();
                if (is_array($intent['latest_charge'] ?? null)) {
                    $transaction = $this->transaction($intent['latest_charge'], $invoice['id'], $order, $offer, $expected);
                    if ($transaction) $transactions[] = $transaction;
                }
                if (($intent['status'] ?? '') === 'succeeded' && is_array($intent['latest_charge'] ?? null) &&
                    ($intent['latest_charge']['amount'] ?? 0) === $expected && $this->healthyCharge($intent['latest_charge'])) { $valid = true; }
            }
            if ($valid && $needsAccess) { $paidThrough = max($paidThrough, $end); }
        }
        if (!empty($sub['ended_at'])) { $paidThrough = min($paidThrough, (int)$sub['ended_at']); }
        $revoked = !in_array($sub['status'] ?? '', ['active', 'past_due', 'canceled', 'unpaid'], true) || !empty($sub['pause_collection']);
        return ['uid' => $order['uid'], 'purchaseId' => $id, 'analytics' => $order['analytics'] ?? null,
            'transactions' => $transactions, 'purchase' => [
            'environment' => $this->environment, 'offer' => $offer, 'level' => 0, 'stripeId' => $id,
            'amountMinor' => $order['amountMinor'] ?? 5000, 'currency' => 'pln', 'expiresAt' => $paidThrough, 'revoked' => $revoked,
            'status' => $sub['status'], 'cancelAtPeriodEnd' => (bool)($sub['cancel_at_period_end'] ?? false), 'updatedAt' => time(),
        ]];
    }

    private function transaction(array $charge, string $id, array $order, string $offer, ?int $expected = null): ?array
    {
        if (empty($order['analytics']) || ($charge['livemode'] ?? null) !== PaymentEnvironment::isLive($this->environment) ||
            ($charge['paid'] ?? false) !== true || ($charge['captured'] ?? false) !== true || ($charge['currency'] ?? '') !== 'pln') return null;
        $amount = $expected ?? $order['amountMinor'] ?? ['level_24h' => 1000, 'subscription' => 5000, 'annual'=>50000, 'permanent' => 50000][$offer];
        if (($charge['amount'] ?? 0) !== $amount) return null;
        $refunds = [];
        if (($charge['amount_refunded'] ?? 0) > 0) {
            foreach ($this->stripe->refunds->all(['charge' => $charge['id'], 'limit' => 100])->autoPagingIterator() as $refund) {
                if ($refund->status === 'succeeded') $refunds[] = ['id' => $refund->id, 'amountMinor' => $refund->amount, 'created' => $refund->created];
            }
        }
        return ['id' => $id, 'offer' => $offer, 'level' => (int)($order['level'] ?? 0), 'amountMinor' => $amount,
            'paidAt' => (int)($charge['created'] ?? 0), 'refunds' => $refunds];
    }
}
