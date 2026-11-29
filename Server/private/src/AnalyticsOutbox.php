<?php
declare(strict_types=1);
namespace EggO\Payments;

/** Independent of access fulfillment. Failed reporting stays queued for retry. */
final class AnalyticsOutbox
{
    private readonly JsonFiles $files;
    public function __construct(private readonly string $directory, private readonly array $config,
        private readonly string $environment, private readonly ?\Closure $transport = null)
    {
        $this->files = new JsonFiles($directory);
    }
    public function record(array $record): void
    {
        foreach (AnalyticsEvents::build($record, $this->environment) as $key => $payload) {
            $this->files->locked($key, function () use ($key, $payload): void {
                if ($this->files->read($key) === null) $this->files->write($key,
                    ['state' => 'pending', 'payload' => $payload, 'attempts' => 0, 'createdAt' => time(), 'environment' => $this->environment]);
            });
        }
        $this->drain(3);
    }
    public function drain(int $limit = 25): array
    {
        $counts = ['sent' => 0, 'validated' => 0, 'pending' => 0, 'failed' => 0, 'expired' => 0];
        if (($this->config['enabled'] ?? false) !== true) return $counts;
        if (!in_array($this->environment, ['live', 'sandbox'], true) || ($this->config['environment'] ?? '') !== $this->environment ||
            !preg_match('/^G-[A-Z0-9]+$/D', $this->config['measurementId'] ?? '') ||
            !preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $this->config['apiSecret'] ?? '')) throw new Problem(503, 'analytics_configuration_required');
        $processed = 0;
        foreach (glob($this->directory . '/*.json') ?: [] as $path) {
            if ($processed >= $limit) break;
            $key = basename($path, '.json');
            $result = $this->files->locked($key, function () use ($key, &$processed): string {
                $record = $this->files->read($key);
                if (!$record || $record['state'] !== 'pending') return 'skip';
                if (($record['retryAt'] ?? 0) > time()) return 'pending';
                $processed++;
                if (($record['payload']['timestamp_micros'] ?? 0) < (time() - 71 * 3600) * 1000000) {
                    $record['state'] = 'expired'; $this->files->write($key, $record); return 'expired';
                }
                try {
                    $valid = $this->transport ? ($this->transport)($record['payload'], $this->environment === 'sandbox') : $this->send($record['payload']);
                    if (!$valid) throw new \RuntimeException('Analytics transport failed');
                    $record['state'] = $this->environment === 'sandbox' ? 'validated' : 'sent';
                    $record['finishedAt'] = time(); $this->files->write($key, $record); return $record['state'];
                } catch (\Throwable) {
                    $record['attempts']++; $record['retryAt'] = time() + min(3600, 30 * (2 ** min(7, $record['attempts'])));
                    $this->files->write($key, $record); return 'failed';
                }
            });
            if (isset($counts[$result])) $counts[$result]++;
        }
        return $counts;
    }
    private function send(array $payload): bool
    {
        // Debug MP validates only and never records sandbox revenue in live reports.
        $path = $this->environment === 'sandbox' ? '/debug/mp/collect' : '/mp/collect';
        $url = 'https://www.google-analytics.com' . $path . '?' . http_build_query([
            'measurement_id' => $this->config['measurementId'], 'api_secret' => $this->config['apiSecret']]);
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        $response = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($response === false || $status < 200 || $status >= 300) return false;
        if ($this->environment === 'sandbox') {
            $body = json_decode($response, true);
            return is_array($body) && ($body['validationMessages'] ?? null) === [];
        }
        return true;
    }
}
