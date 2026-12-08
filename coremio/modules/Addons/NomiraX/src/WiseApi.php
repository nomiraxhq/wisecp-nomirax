<?php

namespace NomiraX\WiseCp;

/**
 * WiseCP's own admin REST API (/api/v1/admin, documented at dev.wisecp.com), called on this server
 * with the admin API key the operator created for the module. Used for everything the module reads
 * or writes in WiseCP, so the module relies only on documented endpoints.
 */
final class WiseApi
{
    /** @var Settings */
    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    /** @return array the "data" of the answer */
    public function get(string $path, array $query = [])
    {
        return $this->call('GET', $path . ($query ? '?' . http_build_query($query) : ''));
    }

    public function post(string $path, array $body)
    {
        return $this->call('POST', $path, $body);
    }

    public function patch(string $path, array $body)
    {
        return $this->call('PATCH', $path, $body);
    }

    private function call(string $method, string $path, ?array $body = null)
    {
        $url = $this->settings->wisecpUrl() . '/api/v1/admin' . $path;
        $json = $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $r = Http::request($method, $url, [
            'Authorization: Bearer ' . $this->settings->wisecpKey(),
            'Content-Type: application/json',
            'Accept: application/json',
        ], $json, 20);
        $decoded = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $msg = is_array($decoded) ? ($decoded['error']['message'] ?? $decoded['error']['code'] ?? '') : '';
            throw new WiseApiException($r['status'], 'WiseCP API ' . $method . ' ' . $path . ' answered ' . $r['status'] . ($msg !== '' ? ': ' . $msg : '.'));
        }
        return is_array($decoded) && array_key_exists('data', $decoded) ? $decoded['data'] : $decoded;
    }
}

final class WiseApiException extends \RuntimeException
{
    /** @var int */
    public $status;

    public function __construct(int $status, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
