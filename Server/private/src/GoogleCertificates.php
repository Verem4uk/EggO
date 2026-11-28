<?php
declare(strict_types=1);

namespace EggO\Payments;

final class GoogleCertificates
{
    private const URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';

    public function __construct(private readonly JsonFiles $files) {}

    public function forKey(string $kid): array
    {
        return $this->files->locked('firebase-certificates', function () use ($kid): array {
            $now = time();
            $cached = $this->files->read('firebase-certificates');
            if ($cached !== null && $cached['expiresAt'] > $now &&
                (isset($cached['keys'][$kid]) || $now - $cached['fetchedAt'] < 60)) {
                return $cached['keys'];
            }
            $maxAge = 300;
            $body = '';
            $curl = curl_init(self::URL);
            curl_setopt_array($curl, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$maxAge): int {
                    if (stripos($line, 'Cache-Control:') === 0 && preg_match('/max-age=(\d+)/i', $line, $match)) {
                        $maxAge = max(1, min(86400, (int)$match[1]));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 65536) { return 0; }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $success = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            unset($curl);
            if ($success === false || $status !== 200) { throw new Problem(503, 'identity_service_unavailable'); }
            try { $keys = json_decode($body, true, 16, JSON_THROW_ON_ERROR); }
            catch (\JsonException) { throw new Problem(503, 'identity_service_unavailable'); }
            if (!is_array($keys) || !$keys) { throw new Problem(503, 'identity_service_unavailable'); }
            foreach ($keys as $name => $certificate) {
                if (!is_string($name) || !is_string($certificate) || !str_contains($certificate, 'BEGIN CERTIFICATE')) {
                    throw new Problem(503, 'identity_service_unavailable');
                }
            }
            $this->files->write('firebase-certificates', ['keys' => $keys, 'fetchedAt' => $now, 'expiresAt' => $now + $maxAge]);
            return $keys;
        });
    }
}
