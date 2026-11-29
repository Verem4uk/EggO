<?php
declare(strict_types=1);
namespace EggO\Payments;

final class AnalyticsContext
{
    public static function parse(mixed $input): ?array
    {
        if ($input === null) return null;
        // CheckoutRequest keeps JSON objects as stdClass to distinguish an
        // object request body from a JSON array. Normalize the nested object.
        if ($input instanceof \stdClass) $input = (array)$input;
        if (!is_array($input) || array_diff(array_keys($input), ['consent', 'clientId', 'sessionId']) ||
            ($input['consent'] ?? false) !== true || !is_string($input['clientId'] ?? null) ||
            !preg_match('/^\d{1,20}\.\d{1,20}$/D', $input['clientId']) || !is_string($input['sessionId'] ?? null) ||
            !preg_match('/^\d{1,20}$/D', $input['sessionId'])) {
            throw new Problem(422, 'invalid_analytics_context');
        }
        return ['consent' => true, 'clientId' => $input['clientId'], 'sessionId' => $input['sessionId'], 'capturedAt' => time()];
    }
}
