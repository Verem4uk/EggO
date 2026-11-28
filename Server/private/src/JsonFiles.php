<?php
declare(strict_types=1);

namespace EggO\Payments;

/** Private, small-volume storage for pending checkouts, locks and certificate cache. */
final class JsonFiles
{
    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new Problem(503, 'storage_unavailable');
        }
    }

    private function path(string $key): string
    {
        if (!preg_match('/^[a-z0-9-]{1,120}$/D', $key)) {
            throw new \InvalidArgumentException('Invalid storage key');
        }
        return $this->directory . DIRECTORY_SEPARATOR . $key;
    }

    public function locked(string $key, callable $action): mixed
    {
        $handle = fopen($this->path($key) . '.lock', 'c');
        if ($handle === false) { throw new Problem(503, 'storage_unavailable'); }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) { throw new Problem(409, 'request_in_progress'); }
            return $action();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function read(string $key): ?array
    {
        $path = $this->path($key) . '.json';
        if (!is_file($path)) { return null; }
        $contents = file_get_contents($path);
        if ($contents === false) { throw new Problem(503, 'storage_unavailable'); }
        try { $value = json_decode($contents, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new Problem(503, 'storage_corrupt'); }
        if (!is_array($value)) { throw new Problem(503, 'storage_corrupt'); }
        return $value;
    }

    /** Call under locked() when updating a shared record. */
    public function write(string $key, array $value): void
    {
        $path = $this->path($key) . '.json';
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $data = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (file_put_contents($temporary, $data, LOCK_EX) !== strlen($data)) {
                throw new Problem(503, 'storage_unavailable');
            }
            chmod($temporary, 0600);
            if (!rename($temporary, $path)) { throw new Problem(503, 'storage_unavailable'); }
        } finally {
            if (is_file($temporary)) { unlink($temporary); }
        }
    }

    public function limit(string $identity, int $maximum, int $seconds): void
    {
        $key = 'limit-' . hash('sha256', $identity);
        $this->locked($key, function () use ($key, $maximum, $seconds): void {
            $now = time();
            $record = $this->read($key) ?? ['start' => $now, 'count' => 0];
            if ($now - $record['start'] >= $seconds) { $record = ['start' => $now, 'count' => 0]; }
            if ($record['count'] >= $maximum) { throw new Problem(429, 'rate_limited'); }
            $record['count']++;
            $this->write($key, $record);
        });
    }
}
