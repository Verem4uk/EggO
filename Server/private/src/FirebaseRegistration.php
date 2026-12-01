<?php
declare(strict_types=1);
namespace EggO\Payments;

final class FirebaseRegistration
{
    public function __construct(private readonly string $project, private readonly GoogleAccessToken $token,
        private readonly JsonFiles $files) {}

    public function createdAt(string $uid): int
    {
        $key = 'registration-' . hash('sha256', $this->project . ':' . $uid);
        // A recreated Auth account has a new UID. Cache only the immutable creation time.
        $saved = $this->files->read($key);
        if (is_int($saved['createdAt'] ?? null)) return $saved['createdAt'];
        $curl = curl_init('https://identitytoolkit.googleapis.com/v1/projects/' . rawurlencode($this->project) . '/accounts:lookup');
        curl_setopt_array($curl, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$this->token->get(), 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode(['localId'=>[$uid]], JSON_THROW_ON_ERROR),
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>20, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
        $raw = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!is_string($raw) || $status !== 200) throw new Problem(503, 'registration_lookup_unavailable');
        $user = json_decode($raw, true, 32, JSON_THROW_ON_ERROR)['users'][0] ?? [];
        if (($user['localId'] ?? '') !== $uid) throw new Problem(503, 'registration_identity_mismatch');
        if (!ctype_digit((string)($user['createdAt'] ?? ''))) throw new Problem(503, 'registration_date_unavailable');
        $created = intdiv((int)$user['createdAt'], 1000);
        $this->files->write($key, ['createdAt'=>$created]);
        return $created;
    }
}
