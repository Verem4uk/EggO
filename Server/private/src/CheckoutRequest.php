<?php
declare(strict_types=1);

namespace EggO\Payments;

final class CheckoutRequest
{
    public static function origin(array $server, array $allowed): string
    {
        $origin = $server['HTTP_ORIGIN'] ?? '';
        if (!is_string($origin) || !in_array($origin, $allowed, true)) { throw new Problem(403, 'origin_not_allowed'); }
        return $origin;
    }

    public static function parse(array $server, string $body): array
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'POST') { throw new Problem(405, 'method_not_allowed'); }
        $type = strtolower(trim(explode(';', $server['CONTENT_TYPE'] ?? '', 2)[0]));
        if ($type !== 'application/json') { throw new Problem(415, 'json_required'); }
        if (strlen($body) > 4096) { throw new Problem(413, 'request_too_large'); }
        $authorization = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!is_string($authorization) || strlen($authorization) > 16400 ||
            !preg_match('/^Bearer ([^\s]+)$/D', $authorization, $match)) { throw new Problem(401, 'sign_in_required'); }
        try { $input = json_decode($body, false, 16, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new Problem(400, 'invalid_json'); }
        if (!$input instanceof \stdClass) { throw new Problem(400, 'json_object_required'); }
        return ['token' => $match[1], 'input' => (array)$input];
    }
}
