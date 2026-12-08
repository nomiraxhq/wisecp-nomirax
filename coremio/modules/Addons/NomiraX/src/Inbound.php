<?php

namespace NomiraX\WiseCp;

/**
 * What NomiraX sends (POST {wisecp}/api/v1/nomirax/webhook): ticket.reply, ticket.close,
 * ticket.reopen, signed with the module's API key. A reply is posted through WiseCP's admin API with
 * the agent's name as its author (author_name); WiseCP sends the customer its "Ticket Answered" notice.
 * Every delivery is answered idempotently by its X-NomiraX-Delivery id.
 */
final class Inbound
{
    public const MAX_SKEW_SECONDS = 300;

    /** @return array{0:int,1:array} */
    public function handle(string $body, array $headers): array
    {
        $h = array_change_key_case($headers, CASE_LOWER);
        $first = function (string $name) use ($h) {
            $v = $h[$name] ?? '';
            return is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
        };
        $settings = Settings::load();
        if (!$settings->isConfigured()) {
            return [503, ['ok' => false, 'error' => 'The NomiraX module is not configured.']];
        }
        $ts = $first('x-nomirax-timestamp');
        if (!ctype_digit($ts) || abs(time() - (int) $ts) > self::MAX_SKEW_SECONDS) {
            return [401, ['ok' => false, 'error' => 'Missing or stale timestamp; check the server clock.']];
        }
        if (!hash_equals(NxClient::sign($settings->apiKey(), (int) $ts, $body), trim($first('x-nomirax-signature')))) {
            return [401, ['ok' => false, 'error' => 'Invalid signature: the API key in the module does not match NomiraX.']];
        }
        $payload = json_decode($body, true);
        if (!is_array($payload)) {
            return [400, ['ok' => false, 'error' => 'The body is not JSON.']];
        }
        $delivery = $first('x-nomirax-delivery') ?: (string) ($payload['deliveryId'] ?? '');
        if ($delivery === '' || strlen($delivery) > 64) {
            return [400, ['ok' => false, 'error' => 'Missing delivery id.']];
        }
        if ($seen = Store::delivery($delivery)) {
            return [200, $seen + ['duplicate' => true]];
        }

        $ticketId = (int) ($payload['ticket']['panelTicketId'] ?? 0);
        $api = new WiseApi($settings);
        try {
            $api->get('/tickets/' . $ticketId);
        } catch (WiseApiException $e) {
            return [$e->status === 404 ? 404 : 502, ['ok' => false, 'error' => $e->getMessage()]];
        }

        try {
            switch ((string) ($payload['event'] ?? '')) {
                case 'ticket.reply':
                    $answer = $this->reply($settings, $api, $ticketId, $payload['message'] ?? []);
                    break;
                case 'ticket.close':
                    $api->patch('/tickets/' . $ticketId, ['status' => 'solved']);
                    $answer = [200, ['ok' => true]];
                    break;
                case 'ticket.reopen':
                    $api->patch('/tickets/' . $ticketId, ['status' => 'open']);
                    $answer = [200, ['ok' => true]];
                    break;
                default:
                    return [400, ['ok' => false, 'error' => 'Unknown event.']];
            }
        } catch (WiseApiException $e) {
            // WiseCP refused (4xx: a permanent problem, e.g. a locked ticket) or failed (5xx: retry).
            return [$e->status >= 500 ? 502 : 422, ['ok' => false, 'error' => $e->getMessage()]];
        } catch (\Throwable $e) {
            return [500, ['ok' => false, 'error' => $e->getMessage()]];
        }
        if ($answer[0] === 200) {
            Store::saveDelivery($delivery, $answer[1]);
        }
        return $answer;
    }

    /** @return array{0:int,1:array} */
    private function reply(Settings $settings, WiseApi $api, int $ticketId, array $message): array
    {
        $text = trim((string) ($message['bodyHtml'] ?? '')) !== '' ? (string) $message['bodyHtml'] : nl2br(htmlspecialchars((string) ($message['body'] ?? ''), ENT_QUOTES, 'UTF-8'));
        $author = trim((string) ($message['staffName'] ?? ''));
        if ($author === '') {
            return [422, ['ok' => false, 'error' => 'The reply names no staff member. Check the staff mapping in NomiraX.']];
        }
        $files = [];
        $client = new NxClient($settings);
        foreach (($message['attachments'] ?? []) as $a) {
            if (!empty($a['path'])) {
                $files[] = ['name' => (string) ($a['name'] ?? 'file'), 'content' => base64_encode($client->download((string) $a['path']))];
            }
        }
        $body = ['message' => $text, 'author_name' => $author, 'notify_client' => true];
        if ($files) {
            $body['attachments'] = $files;
        }
        try {
            $created = $api->post('/tickets/' . $ticketId . '/messages', $body);
        } catch (WiseApiException $e) {
            if (!$files || $e->status >= 500) {
                throw $e;
            }
            // The attachment format is not documented: post the reply without them rather than lose it.
            unset($body['attachments']);
            $body['message'] .= '<p><em>(' . count($files) . ' attachment(s) could not be added here; they are on the ticket in NomiraX.)</em></p>';
            $created = $api->post('/tickets/' . $ticketId . '/messages', $body);
        }
        $replyId = $created['id'] ?? $created['reply_id'] ?? ($created['message']['id'] ?? null);
        return [200, ['ok' => true, 'panelMessageId' => $replyId !== null ? Events::messageKey($replyId) : null]];
    }
}
