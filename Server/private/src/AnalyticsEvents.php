<?php
declare(strict_types=1);
namespace EggO\Payments;

/** Revenue is built exclusively from verified Stripe charges/invoices/refunds. */
final class AnalyticsEvents
{
    public static function build(array $record, string $environment, ?int $now = null): array
    {
        $now ??= time(); $context = $record['analytics'] ?? null;
        if (!is_array($context) || ($context['consent'] ?? false) !== true ||
            !preg_match('/^\d{1,20}\.\d{1,20}$/D', $context['clientId'] ?? '') ||
            !in_array($environment, ['sandbox', 'live'], true)) return [];
        $result = [];
        foreach ($record['transactions'] ?? [] as $transaction) {
            $offer = $transaction['offer'] ?? '';
            $base = ['level_24h' => 1000, 'subscription' => 5000, 'annual' => 50000, 'permanent' => 50000][$offer] ?? 0;
            $expected = $transaction['amountMinor'] ?? 0;
            if (!$base || !in_array($expected, [$base, intdiv($base, 2)], true) ||
                !preg_match('/^(cs_test_|cs_live_|in_)[A-Za-z0-9_]+$/D', $transaction['id'] ?? '')) continue;
            $params = ['transaction_id' => $transaction['id'], 'currency' => 'PLN', 'value' => $expected / 100,
                'app_environment' => $environment, 'offer' => $offer, 'engagement_time_msec' => 1];
            if ($now - ($context['capturedAt'] ?? 0) <= 86400 && preg_match('/^\d{1,20}$/D', $context['sessionId'] ?? ''))
                $params['session_id'] = $context['sessionId'];
            $item = ['item_id' => 'eggo_' . $offer, 'item_name' => ['level_24h' => 'EggO Level 24h', 'subscription' => 'EggO Monthly', 'annual' => 'EggO Annual', 'permanent' => 'EggO Forever'][$offer],
                'price' => $expected / 100, 'quantity' => 1];
            if ($offer === 'level_24h') {
                $level = $transaction['level'] ?? 0;
                if (!is_int($level) || $level < 3 || $level > 7) continue;
                $params['level'] = $level; $item['item_variant'] = 'level_' . $level;
            }
            $purchase = $params; $purchase['items'] = [$item];
            $payload = static fn(string $event, array $parameters, int $created): array => [
                'client_id' => $context['clientId'], 'timestamp_micros' => $created * 1000000,
                'consent' => ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'],
                'events' => [['name' => $event, 'params' => $parameters]]];
            $paidAt = (int)($transaction['paidAt'] ?? 0);
            if ($paidAt > $now - 71 * 3600 && $paidAt <= $now + 60)
                $result['purchase-' . hash('sha256', $environment . ':' . $transaction['id'])] = $payload('purchase', $purchase, $paidAt);
            foreach ($transaction['refunds'] ?? [] as $refund) {
                $created = (int)($refund['created'] ?? 0); $amount = $refund['amountMinor'] ?? 0;
                if (!preg_match('/^re_[A-Za-z0-9_]+$/D', $refund['id'] ?? '') || !is_int($amount) || $amount <= 0 || $amount > $expected ||
                    $created <= $now - 71 * 3600 || $created > $now + 60) continue;
                $refundParams = $params; $refundParams['value'] = $amount / 100;
                $result['refund-' . hash('sha256', $environment . ':' . $refund['id'])] = $payload('refund', $refundParams, $created);
            }
        }
        return $result;
    }
}
