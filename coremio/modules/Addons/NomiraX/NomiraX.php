<?php
/**
 * NomiraX for WiseCP 5
 *
 * Your customers keep opening and answering support tickets in the WiseCP client area; your agents
 * answer them from NomiraX. Works only with an API key issued on the WiseCP integration's screen in
 * NomiraX (Integrations > WiseCP); every call in both directions is signed with it.
 *
 * @license MIT
 */

namespace WISECP\Modules\Addons;

use NomiraX\WiseCp\Inbound;
use NomiraX\WiseCp\Outbox;
use NomiraX\WiseCp\Settings;
use NomiraX\WiseCp\Store;
use NomiraX\WiseCp\Sync;
use NomiraX\WiseCp\Version;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

class NomiraX extends AddonModule
{
    public function fields(): array
    {
        $s = $this->config['settings'] ?? [];
        $masked = function ($v) {
            return ($v ?? '') !== '' ? '********' : '';
        };
        return [
            'nomirax_url' => ['name' => 'NomiraX address', 'type' => 'text', 'wrap_width' => 100, 'value' => $s['nomirax_url'] ?? '',
                'description' => 'Shown on the WiseCP integration screen in NomiraX, e.g. https://yourcompany.nomirax.com'],
            'api_key' => ['name' => 'NomiraX API key', 'type' => 'password', 'wrap_width' => 100, 'value' => $masked($s['api_key'] ?? ''),
                'description' => 'Starts with nxp_; from Integrations > WiseCP in NomiraX. The module works only with this key.'],
            'wisecp_url' => ['name' => 'WiseCP address', 'type' => 'text', 'wrap_width' => 100, 'value' => $s['wisecp_url'] ?? '',
                'description' => 'This WiseCP\'s own https address. NomiraX posts replies to {address}/api/v1/nomirax/webhook.'],
            'wisecp_key' => ['name' => 'WiseCP API key', 'type' => 'password', 'wrap_width' => 100, 'value' => $masked($s['wisecp_key'] ?? ''),
                'description' => 'An admin key from Settings > API Credentials (scopes Tickets/* and Clients/*), owned by a staff account that may answer tickets. Used only on this server.'],
            'departments' => ['name' => 'Departments', 'type' => 'text', 'wrap_width' => 100, 'value' => $s['departments'] ?? '',
                'description' => 'Optional: comma-separated department IDs to send to NomiraX. Empty = all.'],
        ];
    }

    public function save_fields($fields = [])
    {
        $old = $this->config['settings'] ?? [];
        foreach (['api_key', 'wisecp_key'] as $secret) {
            $v = trim((string) ($fields[$secret] ?? ''));
            // "********" or empty: keep the stored value.
            $fields[$secret] = ($v === '' || $v === '********') ? ($old[$secret] ?? '') : Settings::encrypt($v);
        }
        foreach (['nomirax_url', 'wisecp_url'] as $url) {
            $fields[$url] = rtrim(trim((string) ($fields[$url] ?? '')), '/');
        }
        if ($fields['nomirax_url'] !== '' && stripos($fields['nomirax_url'], 'https://') !== 0) {
            $this->error = 'The NomiraX address must start with https://';
            return false;
        }
        if ($fields['wisecp_url'] !== '' && stripos($fields['wisecp_url'], 'https://') !== 0) {
            $this->error = 'The WiseCP address must start with https:// (NomiraX sends replies only over https).';
            return false;
        }
        return $fields;
    }

    public function enable(): bool
    {
        Store::dir('outbox');
        Store::dir('deliveries');
        $guard = Store::dir() . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($guard)) {
            file_put_contents($guard, "Require all denied\nDeny from all\n");
        }
        return true;
    }

    public function disable(): bool
    {
        return true; // the outbox is kept: events still waiting must not be lost
    }

    public function uninstall(): bool
    {
        return true; // storage/ is left in place; delete the module folder to remove everything
    }

    public function adminArea(): array
    {
        $notice = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['nomirax_action']) && $this->tokenOk()) {
            try {
                switch ((string) $_POST['nomirax_action']) {
                    case 'test':
                        $r = Sync::run(true);
                        $bad = array_filter($r['results'] ?? [], function ($x) {
                            return empty($x['ok']);
                        });
                        $notice = $bad ? $this->alert('warning', 'NomiraX answered, but refused part of the test: ' . (reset($bad)['error'] ?? 'unknown'))
                            : $this->alert('success', 'Connected. NomiraX received the staff list, the departments and the module\'s address.');
                        break;
                    case 'retry':
                        $n = Outbox::retryFailed();
                        Sync::run();
                        $notice = $this->alert('info', $n . ' refused event(s) queued again.');
                        break;
                }
            } catch (\Throwable $e) {
                Store::set('last_error', gmdate('c') . ' ' . $e->getMessage());
                $notice = $this->alert('danger', $e->getMessage());
            }
        }
        $s = Settings::load();
        $e = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $rows = [
            'NomiraX address' => $s->nomiraxUrl() ?: '-',
            'NomiraX API key' => strpos($s->apiKey(), 'nxp_') === 0 ? substr($s->apiKey(), 0, 12) . '…' : 'not set',
            'Reply address' => $s->wisecpUrl() !== '' ? $s->wisecpUrl() . '/api/v1/nomirax/webhook' : '-',
            'Module version' => Version::MODULE,
            'Last event delivered' => Store::get('last_success', '-'),
            'Last heartbeat' => Store::get('last_heartbeat', '-'),
            'Last catch-up' => Store::get('last_reconcile', '-'),
            'Waiting to be sent' => (string) Outbox::backlog(),
            'Last error' => Store::get('last_error', '-'),
        ];
        $html = $notice;
        if (!$s->isConfigured()) {
            $html .= $this->alert('warning', 'Not connected yet. In NomiraX open Integrations > WiseCP, connect this panel and copy the NomiraX address and API key into this module\'s settings; also enter this WiseCP\'s address and a WiseCP admin API key.');
        }
        $html .= '<table class="table"><tbody>';
        foreach ($rows as $k => $v) {
            $html .= '<tr><th style="width:220px">' . $e($k) . '</th><td>' . $e($v) . '</td></tr>';
        }
        $html .= '</tbody></table>';
        if ($s->isConfigured()) {
            $html .= $this->button('test', 'Test connection');
        }
        $failed = Outbox::failed();
        if ($failed) {
            $html .= '<h4>Refused by NomiraX</h4><table class="table"><tbody>';
            foreach ($failed as $f) {
                $html .= '<tr><td>' . $e($f['kind'] ?? '') . '</td><td>' . $e($f['createdAt'] ?? '') . '</td><td>' . $e($f['error'] ?? '') . '</td></tr>';
            }
            $html .= '</tbody></table>' . $this->button('retry', 'Retry refused events');
        }
        $html .= '<p style="margin-top:16px;color:#777">Replies written in NomiraX appear here as staff replies with the agent\'s name. Map each staff account to its NomiraX agent on the Staff tab of the WiseCP integration in NomiraX. WiseCP\'s cron must run.</p>';
        return ['page_title' => 'NomiraX', 'breadcrumbs' => [], 'content' => $html];
    }

    /** POST {wisecp}/api/v1/nomirax/webhook: what NomiraX sends (registered in router.php / hooks.php). */
    public function api_webhook($request, $match = [])
    {
        $body = (string) ($request->rawBody ?? file_get_contents('php://input'));
        $headers = (array) ($request->headers ?? (function_exists('getallheaders') ? getallheaders() : []));
        [$status, $answer] = (new Inbound())->handle($body, $headers);
        foreach (['\WISECP\Api\Response', '\Response'] as $cls) {
            if (class_exists($cls) && method_exists($cls, 'success')) {
                return $status === 200
                    ? $cls::success($answer, 200)
                    : $cls::error('nomirax_' . $status, (string) ($answer['error'] ?? 'error'), $status, $answer);
            }
        }
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($answer);
        exit;
    }

    private function button(string $action, string $label): string
    {
        $token = $this->token();
        return '<form method="post" style="display:inline-block;margin-right:6px">'
            . '<input type="hidden" name="nomirax_token" value="' . htmlspecialchars($token, ENT_QUOTES) . '">'
            . '<input type="hidden" name="nomirax_action" value="' . htmlspecialchars($action, ENT_QUOTES) . '">'
            . '<button type="submit" class="btn btn-primary">' . htmlspecialchars($label, ENT_QUOTES) . '</button></form>';
    }

    private function token(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        if (empty($_SESSION['nomirax_token'])) {
            $_SESSION['nomirax_token'] = bin2hex(random_bytes(16));
        }
        return (string) $_SESSION['nomirax_token'];
    }

    private function tokenOk(): bool
    {
        $t = $this->token();
        return $t === '' || hash_equals($t, (string) ($_POST['nomirax_token'] ?? ''));
    }

    private function alert(string $type, string $text): string
    {
        return '<div class="alert alert-' . $type . '">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>';
    }
}
