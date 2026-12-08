<?php

namespace NomiraX\WiseCp;

/**
 * The module's settings (stored by WiseCP in the module's config.php). The two keys are kept
 * encrypted with AES-256-GCM under a random secret the module creates in storage/.secret, so the
 * module does not depend on any undocumented WiseCP helper to read them back in a hook or cron.
 */
final class Settings
{
    /** @var array */
    private $values;

    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function load(): self
    {
        $settings = [];
        if (class_exists('\Modules') && method_exists('\Modules', 'Config')) {
            $config = \Modules::Config('Addons', 'NomiraX') ?: [];
            $settings = $config['settings'] ?? [];
        }
        if (!$settings) {
            $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config.php';
            $config = is_file($file) ? (include $file) : [];
            $settings = is_array($config) ? ($config['settings'] ?? []) : [];
        }
        return new self(is_array($settings) ? $settings : []);
    }

    public function nomiraxUrl(): string
    {
        return rtrim(trim((string) ($this->values['nomirax_url'] ?? '')), '/');
    }

    public function apiKey(): string
    {
        return self::decrypt((string) ($this->values['api_key'] ?? ''));
    }

    /** WiseCP's own address (https), for the local REST API and the address NomiraX posts replies to. */
    public function wisecpUrl(): string
    {
        return rtrim(trim((string) ($this->values['wisecp_url'] ?? '')), '/');
    }

    /** A WiseCP admin API key (wak_…, scope Tickets/* and Clients/*), created in WiseCP; it never leaves the server. */
    public function wisecpKey(): string
    {
        return self::decrypt((string) ($this->values['wisecp_key'] ?? ''));
    }

    /** @return int[] */
    public function departments(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) ($this->values['departments'] ?? '')))));
    }

    public function isConfigured(): bool
    {
        return $this->nomiraxUrl() !== '' && strpos($this->apiKey(), 'nxp_') === 0
            && $this->wisecpUrl() !== '' && $this->wisecpKey() !== '';
    }

    public function sendsDepartment(int $id): bool
    {
        $only = $this->departments();
        return count($only) === 0 || in_array($id, $only, true);
    }

    // ───────────────────────── encryption ─────────────────────────

    public static function encrypt(string $plain): string
    {
        if ($plain === '' || strpos($plain, 'enc1:') === 0) {
            return $plain;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, $iv, $tag);
        return 'enc1:' . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $value): string
    {
        if (strpos($value, 'enc1:') !== 0) {
            return trim($value);
        }
        $raw = base64_decode(substr($value, 5), true);
        if ($raw === false || strlen($raw) < 29) {
            return '';
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? '' : $plain;
    }

    private static function secret(): string
    {
        $file = Store::dir() . DIRECTORY_SEPARATOR . '.secret';
        if (!is_file($file)) {
            file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX);
            @chmod($file, 0600);
        }
        return hash('sha256', (string) file_get_contents($file), true);
    }
}
