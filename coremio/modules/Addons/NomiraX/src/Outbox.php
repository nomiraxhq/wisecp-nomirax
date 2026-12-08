<?php

namespace NomiraX\WiseCp;

/**
 * Events waiting to reach NomiraX, one JSON file each. A hook only records the event (the vendor's
 * guidance: never call an external URL inside the customer's request); the minute cron sends them.
 * NomiraX answers every event idempotently, so a retry is always safe.
 */
final class Outbox
{
    private const BATCH = 20;

    /** Records a ticket event. The cron builds it (reads WiseCP) and sends it. */
    public static function record(string $kind, array $data, ?string $messageKey = null): void
    {
        if ($messageKey !== null && (Store::isSent($messageKey) || self::queued($messageKey))) {
            return;
        }
        $id = sprintf('%010d-%s', time(), bin2hex(random_bytes(4)));
        $item = ['kind' => $kind, 'data' => $data, 'messageKey' => $messageKey, 'attempts' => 0, 'next' => time(), 'status' => 'pending', 'error' => null, 'createdAt' => gmdate('c')];
        file_put_contents(Store::dir('outbox') . DIRECTORY_SEPARATOR . $id . '.json', json_encode($item), LOCK_EX);
    }

    public static function backlog(): int
    {
        $n = 0;
        foreach (self::files() as $f) {
            $item = Store::readJson($f);
            $n += ($item['status'] ?? '') === 'pending' ? 1 : 0;
        }
        return $n;
    }

    /** @return array<int,array> failed items (for the admin page) */
    public static function failed(): array
    {
        $out = [];
        foreach (self::files() as $f) {
            $item = Store::readJson($f);
            if (($item['status'] ?? '') === 'failed') {
                $item['file'] = basename($f);
                $out[] = $item;
            }
        }
        return $out;
    }

    public static function retryFailed(): int
    {
        $n = 0;
        foreach (self::files() as $f) {
            $item = Store::readJson($f);
            if (($item['status'] ?? '') === 'failed') {
                $item['status'] = 'pending';
                $item['next'] = time();
                file_put_contents($f, json_encode($item), LOCK_EX);
                $n++;
            }
        }
        return $n;
    }

    /** Builds and sends what is due. Returns how many went through. */
    public static function drain(NxClient $client, Events $events, int $limit = 100): int
    {
        $due = [];
        foreach (self::files() as $f) {
            $item = Store::readJson($f);
            if (($item['status'] ?? '') === 'pending' && (int) ($item['next'] ?? 0) <= time()) {
                $due[$f] = $item;
            }
            if (count($due) >= $limit) {
                break;
            }
        }
        $sent = 0;
        foreach (array_chunk($due, self::BATCH, true) as $chunk) {
            $payloads = [];
            foreach ($chunk as $f => $item) {
                try {
                    $event = self::build($events, $item);
                } catch (\Throwable $e) {
                    self::retry($f, $item, $e->getMessage());
                    continue;
                }
                if ($event === null) {
                    @unlink($f); // nothing to send (a staff or hidden message)
                    continue;
                }
                $event['id'] = basename($f, '.json');
                $payloads[$f] = $event;
            }
            if (!$payloads) {
                continue;
            }
            try {
                $results = $client->sendEvents(array_values($payloads), 20);
            } catch (\Throwable $e) {
                foreach ($payloads as $f => $_) {
                    self::retry($f, $chunk[$f], $e->getMessage());
                }
                Store::set('last_error', gmdate('c') . ' ' . $e->getMessage());
                break;
            }
            foreach ($payloads as $f => $event) {
                $res = $results[$event['id']] ?? null;
                $item = $chunk[$f];
                if ($res !== null && !empty($res['ok'])) {
                    if (!empty($item['messageKey'])) {
                        Store::markSent($item['messageKey']);
                    }
                    @unlink($f);
                    $sent++;
                } elseif ($res !== null && empty($res['retry'])) {
                    $item['status'] = 'failed';
                    $item['error'] = (string) ($res['error'] ?? 'refused');
                    file_put_contents($f, json_encode($item), LOCK_EX);
                } else {
                    self::retry($f, $item, (string) ($res['error'] ?? 'No result for this event.'));
                }
            }
        }
        if ($sent > 0) {
            Store::set('last_success', gmdate('c'));
        }
        return $sent;
    }

    private static function build(Events $events, array $item): ?array
    {
        $d = $item['data'] ?? [];
        switch ($item['kind'] ?? '') {
            case 'opened':
                return $events->message(Events::OPENED, (int) $d['ticketId'], $d['messageId']);
            case 'replied':
                return $events->message(Events::CUSTOMER_REPLIED, (int) $d['ticketId'], $d['messageId']);
            case 'closed':
                return $events->status(Events::CLOSED, (int) $d['ticketId']);
            case 'reopened':
                return $events->status(Events::REOPENED, (int) $d['ticketId']);
            case 'department':
                return $events->status(Events::DEPARTMENT_CHANGED, (int) $d['ticketId'], (int) $d['departmentId']);
            case 'deleted':
                return ['type' => Events::DELETED, 'ticket' => ['id' => (string) $d['ticketId']]];
        }
        return null;
    }

    private static function queued(string $messageKey): bool
    {
        foreach (self::files() as $f) {
            if ((Store::readJson($f)['messageKey'] ?? null) === $messageKey) {
                return true;
            }
        }
        return false;
    }

    private static function retry(string $file, array $item, string $error): void
    {
        $item['attempts'] = (int) ($item['attempts'] ?? 0) + 1;
        $item['next'] = time() + 60 * min(60, (int) pow(2, max(0, $item['attempts'] - 1)));
        $item['error'] = substr($error, 0, 1000);
        file_put_contents($file, json_encode($item), LOCK_EX);
    }

    /** @return string[] oldest first */
    private static function files(): array
    {
        $files = glob(Store::dir('outbox') . DIRECTORY_SEPARATOR . '*.json') ?: [];
        sort($files);
        return $files;
    }
}
