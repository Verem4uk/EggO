<?php
declare(strict_types=1);
namespace EggO\Payments;

use Firebase\JWT\JWT;

final class GoogleAccessToken
{
    public function __construct(private readonly string $path, private readonly string $project,
        private readonly JsonFiles $files,
        private readonly string $scope = 'https://www.googleapis.com/auth/datastore') {}

    public function get(): string
    {
        $key = 'google-token-' . hash('sha256', $this->scope);
        return $this->files->locked($key, function () use ($key): string {
            $cached = $this->files->read($key);
            if (($cached['expiresAt'] ?? 0) > time() + 120) { return $cached['token']; }
            if (!is_file($this->path)) { throw new Problem(503, 'service_account_missing'); }
            $account = json_decode(file_get_contents($this->path), true, 16, JSON_THROW_ON_ERROR);
            if (($account['type'] ?? '') !== 'service_account' || ($account['project_id'] ?? '') !== $this->project ||
                !is_string($account['private_key'] ?? null) || !is_string($account['client_email'] ?? null) ||
                !str_ends_with($account['client_email'], '.iam.gserviceaccount.com')) {
                throw new Problem(503, 'invalid_service_account');
            }
            $now = time();
            $assertion = JWT::encode(['iss' => $account['client_email'], 'scope' => $this->scope,
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600], $account['private_key'], 'RS256');
            $curl = curl_init('https://oauth2.googleapis.com/token');
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion]),
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($body === false || $status !== 200) { throw new Problem(503, 'firebase_authentication_unavailable'); }
            $response = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            if (!is_string($response['access_token'] ?? null)) { throw new Problem(503, 'firebase_authentication_unavailable'); }
            $this->files->write($key, ['token' => $response['access_token'],
                'expiresAt' => $now + min(3600, (int)($response['expires_in'] ?? 0))]);
            return $response['access_token'];
        });
    }
}
