<?php

namespace NomiraX\WiseCp;

/**
 * The module's own state, as JSON files under storage/ (no dependency on WiseCP's table names):
 * - outbox/{id}.json   events waiting to reach NomiraX (retried by the cron)
 * - sent.json          WiseCP messages NomiraX acknowledged (key => time), pruned after 30 days
 * - deliveries/{id}    replies NomiraX sent, so a retried delivery is never written twice
 * - state.json         small key/value state (last heartbeat, last error, last reconciliation)
 */
final class Store
{
    public static function dir(string $sub = ''): string
    {
        $base = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
        $path = $sub === '' ? $base : $base . DIRECTORY_SEPARATOR . $sub;
        if (!is_dir($path)) {
            @mkdir($path, 0750, true);
        }
        return $path;
    }

    public static function get(string $name, $default = null)
    {
        $state = self::readJson(self::dir() . DIRECTORY_SEPARATOR . 'state.json');
        return $state[$name] ?? $default;
    }

    public static function set(string $name, $value): void
    {
        $file = self::dir() . DIRECTORY_SEPARATOR . 'state.json';
        self::locked($file, function (array $state) use ($name, $value) {
            $state[$name] = $value;
            return $state;
        });
    }

    public static function isSent(string $key): bool
    {
        $sent = self::readJson(self::dir() . DIRECTORY_SEPARATOR . 'sent.json');
        return isset($sent[$key]);
    }

    public static function markSent(string $key): void
    {
        $file = self::dir() . DIRECTORY_SEPARATOR . 'sent.json';
        self::locked($file, function (array $sent) use ($key) {
            $sent[$key] = time();
            $cutoff = time() - 30 * 86400;
            foreach ($sent as $k => $t) {
                if ($t < $cutoff) {
                    unset($sent[$k]);
                }
            }
            return $sent;
        });
    }

    /** @return array|null the stored answer of a delivery NomiraX already sent */
    public static function delivery(string $id): ?array
    {
        $file = self::dir('deliveries') . DIRECTORY_SEPARATOR . self::safe($id) . '.json';
        return is_file($file) ? self::readJson($file) : null;
    }

    public static function saveDelivery(string $id, array $answer): void
    {
        file_put_contents(self::dir('deliveries') . DIRECTORY_SEPARATOR . self::safe($id) . '.json', json_encode($answer), LOCK_EX);
    }

    public static function readJson(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    public static function safe(string $id): string
    {
        return preg_replace('/[^A-Za-z0-9_.-]/', '_', $id);
    }

    /** Read-modify-write under an exclusive lock (hooks and the cron may run at the same time). */
    private static function locked(string $file, callable $change): void
    {
        $fh = fopen($file, 'c+');
        if (!$fh) {
            return;
        }
        try {
            flock($fh, LOCK_EX);
            $raw = stream_get_contents($fh);
            $data = json_decode($raw === false ? '' : $raw, true);
            $data = $change(is_array($data) ? $data : []);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($data));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
    }
}
