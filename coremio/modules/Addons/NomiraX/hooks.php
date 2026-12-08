<?php
/**
 * NomiraX for WiseCP: ticket events to NomiraX.
 *
 * Only what the customer does is recorded (opening, replying, closing, reopening) plus department
 * changes and deletions. Hooks only write the event to the outbox: the minute cron reads the ticket
 * through WiseCP's API and sends it (the vendor's guidance: no external calls inside the request).
 * Replies NomiraX posts arrive through the webhook route and are never sent back.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use NomiraX\WiseCp\Events;
use NomiraX\WiseCp\Outbox;
use NomiraX\WiseCp\Settings;

if (!function_exists('nomirax_ticket_id')) {
    /** The id of a ticket passed to a hook as an array, an object or an id. */
    function nomirax_ticket_id($ticket): int
    {
        if (is_array($ticket)) {
            return (int) ($ticket['id'] ?? 0);
        }
        if (is_object($ticket)) {
            return (int) ($ticket->id ?? 0);
        }
        return (int) $ticket;
    }

    function nomirax_ticket_department($ticket): int
    {
        if (is_array($ticket)) {
            return (int) ($ticket['department_id'] ?? $ticket['did'] ?? 0);
        }
        if (is_object($ticket)) {
            return (int) ($ticket->department_id ?? $ticket->did ?? 0);
        }
        return 0;
    }

    /** Whether the module is configured and the ticket's department is sent. */
    function nomirax_active($ticket): bool
    {
        try {
            $s = Settings::load();
            if (!$s->isConfigured()) {
                return false;
            }
            $dept = nomirax_ticket_department($ticket);
            return $dept === 0 || $s->sendsDepartment($dept);
        } catch (\Throwable $e) {
            return false;
        }
    }
}

// Opened by the client (client area or e-mail): the opening message is $replyId.
Hook::add('action:ticket.opened_by_client', 10, function ($ticketAfter, $message = null, $clientId = 0, $replyId = 0) {
    $id = nomirax_ticket_id($ticketAfter);
    if ($id > 0 && $replyId && nomirax_active($ticketAfter)) {
        Outbox::record('opened', ['ticketId' => $id, 'messageId' => $replyId], Events::messageKey($replyId));
    }
});

// A client reply (panel, e-mail, guest link).
Hook::add('action:ticket.reply_added_by_client', 10, function ($ticketAfter, $message = null, $clientId = 0, $replyId = 0) {
    $id = nomirax_ticket_id($ticketAfter);
    if ($id > 0 && $replyId && nomirax_active($ticketAfter)) {
        Outbox::record('replied', ['ticketId' => $id, 'messageId' => $replyId], Events::messageKey($replyId));
    }
});

Hook::add('action:ticket.closed_by_client', 10, function ($ticket, $ownerId = 0, $loginId = 0) {
    $id = nomirax_ticket_id($ticket);
    if ($id > 0 && nomirax_active($ticket)) {
        Outbox::record('closed', ['ticketId' => $id]);
    }
});

Hook::add('action:ticket.reopened_by_client', 10, function ($ticket, $ownerId = 0, $loginId = 0) {
    $id = nomirax_ticket_id($ticket);
    if ($id > 0 && nomirax_active($ticket)) {
        Outbox::record('reopened', ['ticketId' => $id]);
    }
});

// Staff status changes in WiseCP: solved closes; open after solved reopens. Other statuses (replied,
// waiting, process) are WiseCP's own bookkeeping, e.g. after a reply NomiraX posted.
Hook::add('action:ticket.status_changed', 10, function ($ticket, $oldStatus = '', $newStatus = '', $newCstatus = null) {
    $id = nomirax_ticket_id($ticket);
    if ($id <= 0 || !nomirax_active($ticket)) {
        return;
    }
    if ($newStatus === 'solved' && $oldStatus !== 'solved') {
        Outbox::record('closed', ['ticketId' => $id]);
    } elseif ($newStatus === 'open' && $oldStatus === 'solved') {
        Outbox::record('reopened', ['ticketId' => $id]);
    }
});

Hook::add('action:ticket.auto_resolved', 10, function ($ticketId, $ticket = null, $delayedDay = 0) {
    $id = (int) $ticketId;
    if ($id > 0 && nomirax_active($ticket ?? $id)) {
        Outbox::record('closed', ['ticketId' => $id]);
    }
});

Hook::add('action:ticket.department_changed', 10, function ($ticket, $oldDepartmentId = 0, $newDepartmentId = 0) {
    $id = nomirax_ticket_id($ticket);
    if ($id > 0 && nomirax_active(['department_id' => (int) $newDepartmentId])) {
        Outbox::record('department', ['ticketId' => $id, 'departmentId' => (int) $newDepartmentId]);
    }
});

// Deleted in WiseCP: NomiraX closes its ticket with a note and deletes nothing.
Hook::add('action:ticket.deleted', 10, function ($ticketId) {
    $id = (int) $ticketId;
    if ($id > 0 && nomirax_active($id)) {
        Outbox::record('deleted', ['ticketId' => $id]);
    }
});

// The route NomiraX posts replies to; also registered in router.php (the docs say routes belong there).
Hook::add('filter:api.routes', 20, function (array &$routes, &$audience) {
    if ($audience !== 'module') {
        return;
    }
    $routes[] = ['POST', 'nomirax/webhook', 'Module:Addons/NomiraX', 'webhook', true];
});

// The minute cron: send the outbox, report health, catch up.
Hook::add('register:cronjobs', 1, function () {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'cronjobs' . DIRECTORY_SEPARATOR . 'NomiraXSync.php';
    CronJobQueue::register(NomiraXSync::TYPE, NomiraXSync::class);
});
