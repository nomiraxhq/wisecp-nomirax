<?php
/**
 * NomiraX for WiseCP: the scheduled task (every minute). Sends the outbox; every 10 minutes reports
 * health with the staff and department lists; every hour catches up on missed client messages.
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

class NomiraXSync
{
    public const TYPE = 'nomirax_sync';
    public const FREQUENCY = 'minute';

    public static function available(): bool
    {
        return \NomiraX\WiseCp\Settings::load()->isConfigured();
    }

    public function handle(array $payload, array $job)
    {
        try {
            \NomiraX\WiseCp\Sync::run();
            return true;
        } catch (\Throwable $e) {
            \NomiraX\WiseCp\Store::set('last_error', gmdate('c') . ' ' . $e->getMessage());
            return ['error' => $e->getMessage()];
        }
    }
}
