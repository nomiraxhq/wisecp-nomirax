<?php

namespace NomiraX\WiseCp;

/**
 * The cron's work, every minute: send the outbox; every 10 minutes report health, staff and
 * departments; every hour catch up on client messages a hook did not record.
 */
final class Sync
{
    public static function run(bool $force = false): array
    {
        $settings = Settings::load();
        if (!$settings->isConfigured()) {
            return ['skipped' => 'not configured'];
        }
        $api = new WiseApi($settings);
        $events = new Events($api);
        $client = new NxClient($settings);
        $done = [];

        if ($force || time() - (int) Store::get('last_reconcile_ts', 0) >= 3600) {
            $done['reconciled'] = self::reconcile($settings, $api, $events);
        }
        $done['sent'] = Outbox::drain($client, $events);

        if ($force || time() - (int) Store::get('last_heartbeat_ts', 0) >= 600) {
            $batch = [];
            try {
                $batch[] = $events->staff() + ['id' => 'sync-staff'];
            } catch (\Throwable $e) {
                Store::set('last_error', gmdate('c') . ' staff list: ' . $e->getMessage());
            }
            try {
                $batch[] = $events->departments() + ['id' => 'sync-departments'];
            } catch (\Throwable $e) {
                Store::set('last_error', gmdate('c') . ' departments: ' . $e->getMessage());
            }
            $batch[] = Events::heartbeat($settings, Outbox::backlog()) + ['id' => 'heartbeat'];
            $done['results'] = $client->sendEvents($batch, 20);
            Store::set('last_heartbeat_ts', time());
            Store::set('last_heartbeat', gmdate('c'));
        }
        return $done;
    }

    /** Queues client messages of open tickets that NomiraX has not acknowledged yet (idempotent there). */
    private static function reconcile(Settings $settings, WiseApi $api, Events $events): int
    {
        $queued = 0;
        foreach (['open', 'waiting', 'process', 'replied'] as $status) {
            $list = Events::items($api->get('/tickets', ['status' => $status, 'limit' => 100]));
            foreach (array_slice($list, 0, 100) as $t) {
                $id = (int) ($t['id'] ?? 0);
                $dept = (int) ($t['department_id'] ?? ($t['department']['id'] ?? 0));
                if ($id <= 0 || !$settings->sendsDepartment($dept)) {
                    continue;
                }
                $first = true;
                foreach ($events->clientMessages($id) as $m) {
                    $key = Events::messageKey($m['id']);
                    if (!Store::isSent($key)) {
                        Outbox::record($first ? 'opened' : 'replied', ['ticketId' => $id, 'messageId' => $m['id']], $key);
                        $queued++;
                    }
                    $first = false;
                }
            }
        }
        Store::set('last_reconcile_ts', time());
        Store::set('last_reconcile', gmdate('Y-m-d\TH:i:s\Z'));
        return $queued;
    }
}
