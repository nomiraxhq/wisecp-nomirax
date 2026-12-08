<?php

namespace NomiraX\WiseCp;

/**
 * Builds NomiraX events (ADR-023 protocol) from WiseCP's admin API. Field names are read defensively
 * (several spellings), because the WiseCP docs describe the shapes only in prose.
 */
final class Events
{
    public const OPENED = 'ticket.opened';
    public const CUSTOMER_REPLIED = 'ticket.customer_replied';
    public const CLOSED = 'ticket.closed';
    public const REOPENED = 'ticket.reopened';
    public const DEPARTMENT_CHANGED = 'ticket.department_changed';
    public const DELETED = 'ticket.deleted';

    /** @var WiseApi */
    private $api;

    public function __construct(WiseApi $api)
    {
        $this->api = $api;
    }

    public static function messageKey($messageId): string
    {
        return 'm' . $messageId;
    }

    /** ticket.opened or ticket.customer_replied for one client message; null when it is a staff or hidden message. */
    public function message(string $type, int $ticketId, $messageId): ?array
    {
        $ticket = $this->api->get('/tickets/' . $ticketId);
        $message = $this->findMessage($ticketId, $messageId);
        if (!$message || !empty($message['is_admin']) || !empty($message['hidden'])) {
            return null;
        }
        return [
            'type' => $type,
            'ticket' => $this->ticket($ticket),
            'client' => $this->client($ticket),
            'message' => [
                'id' => self::messageKey($message['id']),
                'body' => (string) ($message['message'] ?? ''),
                'format' => 'html',
                'createdAt' => self::utc($message['created_at'] ?? null),
                'attachments' => $this->attachments($ticketId, $message['attachments'] ?? []),
            ],
        ];
    }

    public function status(string $type, int $ticketId, ?int $departmentId = null): array
    {
        $ticket = ['id' => (string) $ticketId];
        try {
            $ticket = $this->ticket($this->api->get('/tickets/' . $ticketId));
        } catch (\Throwable $e) {
            // deleted or unreachable: the id is enough
        }
        if ($departmentId !== null) {
            $ticket['departmentId'] = (string) $departmentId;
        }
        return ['type' => $type, 'ticket' => $ticket];
    }

    /** All client messages of a ticket (for the catch-up), oldest first. */
    public function clientMessages(int $ticketId): array
    {
        $list = $this->api->get('/tickets/' . $ticketId . '/messages', ['limit' => 50]);
        $items = self::items($list);
        $out = [];
        foreach ($items as $m) {
            if (empty($m['is_admin']) && empty($m['hidden']) && isset($m['id'])) {
                $out[] = $m;
            }
        }
        usort($out, function ($a, $b) {
            return (int) $a['id'] <=> (int) $b['id'];
        });
        return $out;
    }

    public function staff(): array
    {
        $items = self::items($this->api->get('/tickets/assignable-staff'));
        $staff = [];
        foreach ($items as $s) {
            if (!isset($s['id'])) {
                continue;
            }
            $name = (string) ($s['name'] ?? $s['full_name'] ?? trim(($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? '')));
            $staff[] = [
                'id' => (string) $s['id'],
                'name' => $name !== '' ? $name : 'Staff #' . $s['id'],
                'email' => (string) ($s['email'] ?? ''),
                'active' => !isset($s['status']) || in_array(strtolower((string) $s['status']), ['active', '1', 'true'], true),
            ];
        }
        return ['type' => 'staff.synced', 'staff' => $staff];
    }

    public function departments(): array
    {
        $items = self::items($this->api->get('/tickets/departments'));
        $list = [];
        foreach ($items as $d) {
            if (isset($d['id'])) {
                $list[] = ['id' => (string) $d['id'], 'name' => (string) ($d['name'] ?? $d['title'] ?? ('#' . $d['id']))];
            }
        }
        return ['type' => 'departments.synced', 'departments' => $list];
    }

    public static function heartbeat(Settings $s, int $backlog): array
    {
        return [
            'type' => 'heartbeat',
            'heartbeat' => [
                'connectorVersion' => Version::MODULE,
                'platformVersion' => defined('WISECP_VERSION') ? substr((string) constant('WISECP_VERSION'), 0, 32) : null,
                'outboxBacklog' => $backlog,
                'lastReconcileAt' => Store::get('last_reconcile'),
                'connectorUrl' => $s->wisecpUrl() !== '' ? $s->wisecpUrl() . '/api/v1/nomirax/webhook' : null,
            ],
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    private function findMessage(int $ticketId, $messageId): ?array
    {
        foreach (self::items($this->api->get('/tickets/' . $ticketId . '/messages', ['limit' => 50])) as $m) {
            if ((string) ($m['id'] ?? '') === (string) $messageId) {
                return $m;
            }
        }
        return null;
    }

    private function ticket(array $t): array
    {
        $out = [
            'id' => (string) ($t['id'] ?? ''),
            'number' => (string) ($t['number'] ?? $t['ticket_number'] ?? $t['id'] ?? ''),
            'subject' => (string) ($t['subject'] ?? $t['title'] ?? ''),
            'priority' => self::priority($t['priority'] ?? null),
            'departmentId' => (string) ($t['department_id'] ?? ($t['department']['id'] ?? '')),
        ];
        $service = $t['service'] ?? null;
        if (is_array($service) && !empty($service['id'])) {
            $name = trim(implode(' · ', array_filter([(string) ($service['name'] ?? ''), (string) ($service['domain'] ?? '')])));
            $out['service'] = [
                'type' => (string) ($service['type'] ?? 'service'),
                'id' => (string) $service['id'],
                'name' => $name !== '' ? $name : 'Service #' . $service['id'],
                'status' => (string) ($service['status'] ?? ''),
            ];
        }
        return $out;
    }

    private function client(array $t): array
    {
        $c = is_array($t['client'] ?? null) ? $t['client'] : [];
        $id = (int) ($c['id'] ?? $t['client_id'] ?? $t['user_id'] ?? 0);
        $email = (string) ($c['email'] ?? '');
        $name = (string) ($c['name'] ?? $c['full_name'] ?? trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')));
        if ($email === '' && $id > 0) {
            try {
                $full = $this->api->get('/clients/' . $id);
                $email = (string) ($full['email'] ?? '');
                $name = $name !== '' ? $name : (string) ($full['name'] ?? $full['full_name'] ?? '');
            } catch (\Throwable $e) {
                // keep what the ticket had
            }
        }
        if ($email === '') {
            $email = (string) ($t['email'] ?? $t['client_email'] ?? '');
        }
        return ['id' => $id > 0 ? (string) $id : null, 'email' => $email, 'name' => $name];
    }

    private function attachments(int $ticketId, $list): array
    {
        $files = [];
        foreach (is_array($list) ? array_slice($list, 0, 10) : [] as $a) {
            if (!isset($a['id'])) {
                continue;
            }
            try {
                $f = $this->api->get('/tickets/' . $ticketId . '/attachments/' . $a['id']);
                $data = (string) ($f['content_base64'] ?? $f['content'] ?? $f['data'] ?? '');
                if ($data !== '') {
                    $files[] = ['name' => (string) ($a['uploaded_name'] ?? $a['name'] ?? $f['name'] ?? 'file'), 'contentType' => $f['mime'] ?? null, 'contentBase64' => $data];
                }
            } catch (\Throwable $e) {
                // a file that cannot be read is skipped, not fatal
            }
        }
        return $files;
    }

    public static function items($list): array
    {
        if (!is_array($list)) {
            return [];
        }
        if (isset($list['items']) && is_array($list['items'])) {
            return $list['items'];
        }
        return array_values(array_filter($list, 'is_array'));
    }

    private static function priority($p): string
    {
        $v = strtolower((string) $p);
        if (in_array($v, ['1', 'low'], true)) {
            return 'low';
        }
        if (in_array($v, ['3', 'high'], true)) {
            return 'high';
        }
        if (in_array($v, ['4', 'urgent', 'critical'], true)) {
            return 'urgent';
        }
        return 'medium';
    }

    private static function utc($date): ?string
    {
        if (!$date) {
            return null;
        }
        $ts = strtotime((string) $date);
        return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }
}
