<?php

namespace NomiraX\WiseCp;

/**
 * Calls NomiraX with the module's API key; every call is signed over "{timestamp}.{body}"
 * (a GET signs its path instead of a body).
 */
final class NxClient
{
    public const EVENTS_PATH = '/api/v1/panel-connector/events';

    /** @var Settings */
    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public static function sign(string $key, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $key);
    }

    /** @return array<string,array> results by event id */
    public function sendEvents(array $events, int $timeout = 15): array
    {
        $body = (string) json_encode(['events' => array_values($events)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $r = $this->request('POST', self::EVENTS_PATH, $body, $timeout);
        $json = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $msg = is_array($json) ? ($json['errors'][0]['message'] ?? $json['message'] ?? '') : '';
            throw new \RuntimeException('NomiraX answered ' . $r['status'] . ($msg !== '' ? ': ' . $msg : '.'));
        }
        $out = [];
        foreach (($json['data']['results'] ?? []) as $res) {
            if (isset($res['id'])) {
                $out[(string) $res['id']] = $res;
            }
        }
        return $out;
    }

    public function download(string $path): string
    {
        if (strpos($path, '/api/v1/panel-connector/attachments/') !== 0) {
            throw new \RuntimeException('Unexpected attachment path.');
        }
        $r = $this->request('GET', $path, '', 30);
        if ($r['status'] !== 200) {
            throw new \RuntimeException('NomiraX answered ' . $r['status'] . ' for an attachment.');
        }
        return $r['body'];
    }

    /** @return array{status:int, body:string} */
    private function request(string $method, string $path, string $body, int $timeout): array
    {
        $key = $this->settings->apiKey();
        if ($this->settings->nomiraxUrl() === '' || strpos($key, 'nxp_') !== 0) {
            throw new \RuntimeException('Enter the NomiraX address and API key in the module settings first.');
        }
        $ts = time();
        return Http::request($method, $this->settings->nomiraxUrl() . $path, [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-NomiraX-Key: ' . $key,
            'X-NomiraX-Timestamp: ' . $ts,
            'X-NomiraX-Signature: ' . self::sign($key, $ts, $method === 'GET' ? $path : $body),
            'User-Agent: NomiraX-WiseCP/' . Version::MODULE,
        ], $body, $timeout);
    }
}

final class Version
{
    public const MODULE = '0.1.0';
}
