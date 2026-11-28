<?php
declare(strict_types=1);

namespace EggO\Payments;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

final class FirebaseTokens
{
    public function __construct(private readonly string $projectId, private readonly \Closure $certificates) {}

    public function verify(string $token): string
    {
        if (strlen($token) > 16384 || substr_count($token, '.') !== 2) { throw new Problem(401, 'invalid_identity'); }
        try {
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', $token, 3)[0]));
            if (!is_object($header) || ($header->alg ?? '') !== 'RS256' ||
                !is_string($header->kid ?? null) || $header->kid === '' || strlen($header->kid) > 256) {
                throw new \UnexpectedValueException();
            }
        } catch (\Throwable) { throw new Problem(401, 'invalid_identity'); }

        // Use only Google's fixed certificate endpoint; never a jku/x5u URL from the token.
        $certificates = ($this->certificates)($header->kid);
        if (!isset($certificates[$header->kid])) { throw new Problem(401, 'invalid_identity'); }
        try {
            $claims = JWT::decode($token, new Key($certificates[$header->kid], 'RS256'));
            $now = time();
            if (($claims->aud ?? null) !== $this->projectId ||
                ($claims->iss ?? null) !== 'https://securetoken.google.com/' . $this->projectId ||
                !is_string($claims->sub ?? null) || $claims->sub === '' || strlen($claims->sub) > 128 ||
                !is_int($claims->exp ?? null) || $claims->exp <= $now ||
                !is_int($claims->iat ?? null) || $claims->iat > $now || $claims->iat < 0 ||
                !is_int($claims->auth_time ?? null) || $claims->auth_time > $now || $claims->auth_time < 0) {
                throw new \UnexpectedValueException();
            }
            return $claims->sub;
        } catch (\Throwable) { throw new Problem(401, 'invalid_identity'); }
    }
}
