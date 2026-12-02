<?php
declare(strict_types=1);
namespace EggO\Payments;

/** REST + OAuth works on shared PHP hosting; no Firebase Functions or Blaze required. */
final class FirestoreLedger implements PaymentLedger
{
    private readonly string $documents;
    public function __construct(string $project, private readonly GoogleAccessToken $token,
        private readonly string $environment = 'sandbox')
    {
        if (!preg_match('/^[a-z][a-z0-9-]{4,62}$/D', $project)) { throw new Problem(503, 'invalid_project'); }
        PaymentEnvironment::check($environment);
        $this->documents = 'projects/' . $project . '/databases/(default)/documents';
    }
    private function user(string $uid): string
    {
        if ($uid === '' || strlen($uid) > 128 || str_contains($uid, '/') || $uid === '.' || $uid === '..') {
            throw new Problem(401, 'invalid_identity');
        }
        return $this->documents . '/' . PaymentEnvironment::users($this->environment) . '/' . $uid;
    }
    private function call(string $method, string $path, ?array $body = null, bool $missing = false): ?array
    {
        $url = 'https://firestore.googleapis.com/v1/' . implode('/', array_map('rawurlencode', explode('/', $path)));
        // A colon suffix is part of the REST method, not a document identifier.
        $url = str_replace(['%3Acommit', '%3ArunQuery'], [':commit', ':runQuery'], $url);
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token->get(), 'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR)); }
        $response = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($missing && $status === 404) { return null; }
        if ($status === 409 || $status === 412) { throw new Problem(409, 'ledger_conflict'); }
        if ($response === false || $status < 200 || $status >= 300) {
            $reason = '';
            $error = is_string($response) ? json_decode($response, true) : null;
            foreach ($error['error']['details'] ?? [] as $detail) {
                if (in_array($detail['reason'] ?? '', ['SERVICE_DISABLED', 'IAM_PERMISSION_DENIED', 'BILLING_DISABLED', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT'], true)) {
                    $reason = '_' . strtolower($detail['reason']);
                }
            }
            throw new Problem(503, 'firestore_http_' . $status . $reason);
        }
        return json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    }
    public static function fields(array $values): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            $fields[(string)$key] = match (true) {
                is_bool($value) => ['booleanValue' => $value],
                is_int($value) => ['integerValue' => (string)$value],
                is_string($value) => ['stringValue' => $value],
                is_array($value) => ['mapValue' => ['fields' => (object)self::fields($value)]],
                default => throw new \InvalidArgumentException('Unsupported ledger value'),
            };
        }
        return $fields;
    }
    public static function values(array $fields): array
    {
        $result = [];
        foreach ($fields as $key => $value) {
            $result[$key] = match (true) {
                isset($value['integerValue']) => (int)$value['integerValue'],
                isset($value['booleanValue']) => $value['booleanValue'],
                isset($value['stringValue']) => $value['stringValue'],
                isset($value['timestampValue']) => (int)strtotime($value['timestampValue']),
                isset($value['mapValue']) => self::values($value['mapValue']['fields'] ?? []),
                default => throw new Problem(503, 'invalid_ledger_value'),
            };
        }
        return $result;
    }
    public function access(string $uid): array
    {
        $doc = $this->call('GET', $this->user($uid) . '/entitlements/current', missing: true);
        return $doc ? self::values($doc['fields'] ?? []) : AccessGrants::aggregate([], $this->environment);
    }
    public function apply(string $eventId, string $uid, string $purchaseId, array $purchase): void
    {
        $user = $this->user($uid);
        if (($purchase['environment'] ?? '') !== $this->environment) throw new Problem(422, 'purchase_environment_mismatch');
        $event = $this->documents . '/' . PaymentEnvironment::events($this->environment) . '/' . hash('sha256', $eventId);
        $accessPath = $user . '/entitlements/current';
        $purchasePath = $user . '/purchases/' . hash('sha256', $purchaseId);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if ($this->call('GET', $event, missing: true) !== null) { return; }
            // Read access first. CAS on this document serializes ALL changes to this
            // user's purchases; a concurrent write forces a complete reread/query.
            $previous = $this->call('GET', $accessPath, missing: true);
            $rows = $this->call('POST', $user . ':runQuery', ['structuredQuery' => [
                'from' => [['collectionId' => 'purchases']]]]);
            $purchases = [];
            foreach ($rows as $row) {
                if (isset($row['document'])) { $purchases[$row['document']['name']] = self::values($row['document']['fields'] ?? []); }
            }
            $purchases[$purchasePath] = $purchase;
            $access = AccessGrants::aggregate($purchases, $this->environment);
            // Operator access is independent of payment/refund history. Clients
            // cannot write entitlements; cycle resets never touch this document.
            if (($previous['fields']['manualPermanent']['booleanValue'] ?? false) === true) {
                $access['manualPermanent'] = true;
                $access['permanent'] = true;
            }
            // Client access readers and Firestore security rules use timestamps.
            $accessFields = self::fields($access);
            $stamp = fn(int $seconds): array => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z', $seconds)];
            $accessFields['subscriptionExpiresAt'] = $stamp($access['subscriptionExpiresAt']);
            foreach ($access['levelExpiresAt'] as $level => $expiry) {
                $accessFields['levelExpiresAt']['mapValue']['fields']->{$level} = $stamp($expiry);
            }
            $writes = [
                ['update' => ['name' => $accessPath, 'fields' => $accessFields],
                    'currentDocument' => $previous ? ['updateTime' => $previous['updateTime']] : ['exists' => false]],
                ['update' => ['name' => $purchasePath, 'fields' => self::fields($purchase)]],
                ['update' => ['name' => $event, 'fields' => self::fields(['eventId' => $eventId, 'uid' => $uid,
                    'environment' => $this->environment, 'processedAt' => time()])], 'currentDocument' => ['exists' => false]],
            ];
            try { $this->call('POST', $this->documents . ':commit', ['writes' => $writes]); return; }
            catch (Problem $error) { if ($error->reason !== 'ledger_conflict') { throw $error; } }
        }
        throw new Problem(503, 'ledger_busy_retry');
    }
}
