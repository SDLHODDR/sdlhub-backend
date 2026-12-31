<?php
/*
 * One step on a helpdesk ticket.
 * Request (multipart/form-data, or JSON without files):
 *   id, action, remarks?, assignTo?, deskId?, priority?, rating?, feedback?, documents[]?
 * Actions (who may: hdAllowedActions):
 *   (assign also takes priority?: the manager can set it in the same step)
 *   comment   reply seen by everyone on the ticket; the raiser's reply to "Waiting for raiser"
 *             puts it back In Progress
 *   note      internal note, desk only
 *   assign    manager: to a person of the desk (N/A/P/W -> A); on a resolved ticket (R -> A) it
 *             reopens it, with a reason
 *   start     assignee: A -> P
 *   wait      assignee: needs information from the raiser (A/P -> W), remarks required
 *   resolve   assignee: A/P/W -> R, remarks = the resolution
 *   confirm   raiser: R -> C with a rating 1-5 (feedback optional)
 *   reopen    raiser: R -> A (or N when nobody is assigned), remarks required
 *   cancel    raiser: open -> X, remarks required
 *   transfer  manager: to another desk (-> N, unassigned), remarks required; reopens a resolved ticket
 *   priority  manager: new priority, the due time is worked out again from the raised time
 * Every step is in ept_hd_ticket_log; the other side gets a bell notification and a mail.
 */

require_once __DIR__ . "/hdCommon.php";

$stored = [];
try {
    $me = (string)$empCode;
    $in = !empty($_POST) ? $_POST : ($data ?? []);
    $action = trim((string)($in['action'] ?? ''));

    $t = hdTicketFor(trim((string)($in['id'] ?? '')), $me);
    $roles = $t['_roles'];
    $id = (string)$t['ID'];
    $status = (string)$t['STATUS'];
    if (!in_array($action, hdAllowedActions($t, $roles), true)) {
        hdFail("This step is not possible on the ticket now. Please reload it.", '', 409);
    }

    // The manager assigning or transferring a resolved ticket reopens it (hdAllowedActions).
    $managerReopen = $status === 'R' && in_array($action, ['assign', 'transfer'], true);
    $remarksRequired = in_array($action, ['comment', 'note', 'wait', 'resolve', 'reopen', 'cancel', 'transfer'], true)
        || $managerReopen;
    $labels = [
        'comment' => 'reply', 'note' => 'note', 'wait' => 'information you need', 'resolve' => 'resolution',
        'reopen' => 'reason for reopening', 'cancel' => 'reason for cancelling', 'transfer' => 'reason for the transfer',
    ];
    if ($managerReopen && $action === 'assign') {
        $labels['assign'] = 'reason for reopening';
    }
    $files = in_array($action, ['comment', 'note', 'wait', 'resolve', 'reopen'], true) ? hdUploadedFiles() : [];
    $remarks = hdText($in['remarks'] ?? '', HD_REMARKS_MAX, 'remarks', $labels[$action] ?? 'remarks',
        $remarksRequired && !($files && in_array($action, ['comment', 'note'], true)));

    $desk = hdIsDesk($roles);
    $assignee = trim((string)$t['ASSIGNED_TO']);
    $manager = trim((string)$t['MANAGER_CODE']);
    $raiser = trim((string)$t['RAISED_BY']);
    $myName = hdName($me);
    $internal = $action === 'note';
    $message = "Saved.";

    /* Ticket update guarded by the status it had when the page loaded. */
    $update = function (string $set, array $binds) use ($id, $status, $me) {
        $rid = executeQry(
            "UPDATE EPT_HD_TICKET SET {$set}, CHG_BY = :me, CHG_ON = SYSDATE
              WHERE ID = :id AND STATUS = :old
             RETURNING ID INTO :rid", 'rid', '', $binds + [':id' => $id, ':old' => $status, ':me' => $me]
        );
        if (!$rid) {
            endQry();
            hdFail("The ticket was changed by someone else just now. Please reload it.", '', 409);
        }
    };
    /* The desk's first answer (for response-time figures). */
    $firstResponse = $desk && !$roles['raiser'] ? ", FIRST_RESP_ON = NVL(FIRST_RESP_ON, SYSDATE)" : "";
    /* Reopening by the manager: as the raiser's reopen (the resolution text stays for the record). */
    $reopenSet = $managerReopen ? ", RESOLVED_ON = NULL, RESOLVED_BY = NULL, REOPEN_COUNT = REOPEN_COUNT + 1" : "";

    startQry();
    $logId = null;

    switch ($action) {
        case 'comment':
            $newStatus = ($status === 'W' && $roles['raiser']) ? 'P' : $status;
            $update("STATUS = :st" . $firstResponse, [':st' => $newStatus]);
            $logId = hdLog($id, 'COMMENT', $status, $newStatus !== $status ? $newStatus : null, $remarks, false, $me);
            if ($roles['raiser']) {
                hdNotify([$assignee ?: $manager], $me, $t, 'Reply', "{$myName} replied" . ($newStatus !== $status ? " (back In Progress)." : "."), $remarks);
            } else {
                hdNotify([$raiser], $me, $t, 'Reply', "{$myName} replied on your ticket.", $remarks);
            }
            $message = "Reply added.";
            break;

        case 'note':
            $update("STATUS = STATUS", []);
            $logId = hdLog($id, 'NOTE', null, null, $remarks, true, $me);
            hdNotify([$assignee, $manager], $me, $t, 'Internal Note', "{$myName} added an internal note.", $remarks);
            $message = "Internal note added.";
            break;

        case 'assign':
            $to = trim((string)($in['assignTo'] ?? ''));
            if ($to === '' || !in_array($to, array_column(hdAssignables((string)$t['DESK_ID']), 'value'), true)) {
                endQry();
                hdFail("Please select who should work on it.", 'assignTo');
            }
            if ($to === $assignee && !$managerReopen) {
                endQry();
                hdFail("The ticket is already assigned to " . hdName($to) . ".", 'assignTo');
            }
            // The manager may set the priority in the same step (the due time follows it).
            $priority = trim((string)($in['priority'] ?? ''));
            if ($priority !== '' && !isset(HD_DUE_HOURS[$priority])) {
                endQry();
                hdFail("Please select the priority.", 'priority');
            }
            $newPriority = $priority !== '' && $priority !== (string)$t['PRIORITY'];
            if ($managerReopen) {
                // Reopened: the due time starts again from now, for the (new) priority.
                $hours = HD_DUE_HOURS[$newPriority ? $priority : (string)$t['PRIORITY']] ?? HD_DUE_HOURS['M'];
                $update("STATUS = 'A', ASSIGNED_TO = :assign_to, ASSIGNED_BY = :me, ASSIGNED_ON = SYSDATE" . $reopenSet
                    . ", DUE_ON = SYSDATE + :hours / 24" . ($newPriority ? ", PRIORITY = :pri" : ""),
                    [':assign_to' => $to, ':hours' => (string)$hours] + ($newPriority ? [':pri' => $priority] : []));
            } else {
                $update("STATUS = 'A', ASSIGNED_TO = :assign_to, ASSIGNED_BY = :me, ASSIGNED_ON = SYSDATE" . $firstResponse
                    . ($newPriority ? ", PRIORITY = :pri, DUE_ON = RAISED_ON + :hours / 24" : ""),
                    [':assign_to' => $to] + ($newPriority ? [':pri' => $priority, ':hours' => (string)HD_DUE_HOURS[$priority]] : []));
            }
            $text = ($managerReopen ? "Reopened and assigned to " : "Assigned to ") . hdName($to)
                . ($assignee !== '' && $assignee !== $to ? " (was " . hdName($assignee) . ")" : "");
            if ($newPriority) {
                $text .= ", priority changed from " . masterDataLabel(MASTER_HD_PRIORITY, $t['PRIORITY'])
                    . " to " . masterDataLabel(MASTER_HD_PRIORITY, $priority);
            }
            $logId = hdLog($id, 'ASSIGN', $status, 'A', $text . ($remarks !== '' ? ". " . $remarks : ""), false, $me);
            $due = $newPriority || $managerReopen ? singRec("SELECT TO_CHAR(DUE_ON, 'DD-Mon-YYYY HH24:MI') AS D FROM EPT_HD_TICKET WHERE ID = :id", [':id' => $id])['D'] ?? '' : $t['DUE_TXT'];
            $priText = masterDataLabel(MASTER_HD_PRIORITY, $newPriority ? $priority : $t['PRIORITY']);
            hdNotify([$to], $me, $t, 'Assigned', "Assigned to you by {$myName} ({$priText} priority). Due by " . ($due ?: '-') . ".", $remarks);
            if ($managerReopen) {
                hdNotify([$raiser], $me, $t, 'Reopened', "{$myName} reopened your ticket and assigned it to " . hdName($to) . ".", $remarks);
                if ($assignee !== '' && $assignee !== $to) {
                    hdNotify([$assignee], $me, $t, 'Reopened', "{$myName} reopened the ticket and assigned it to " . hdName($to) . ". No action is needed from you.", $remarks);
                }
            } else {
                hdNotify([$raiser], $me, $t, 'Assigned', "Your ticket is assigned to " . hdName($to) . ".");
            }
            $message = $text . ".";
            break;

        case 'start':
            $update("STATUS = 'P'" . $firstResponse, []);
            $logId = hdLog($id, 'START', $status, 'P', $remarks, false, $me);
            hdNotify([$raiser], $me, $t, 'In Progress', "{$myName} has started working on your ticket.");
            $message = "Ticket is In Progress.";
            break;

        case 'wait':
            $update("STATUS = 'W'" . $firstResponse, []);
            $logId = hdLog($id, 'WAIT', $status, 'W', $remarks, false, $me);
            hdNotify([$raiser], $me, $t, 'Information Needed', "{$myName} needs information from you. Please reply on the ticket.", $remarks);
            $message = "Asked the raiser for information.";
            break;

        case 'resolve':
            $update("STATUS = 'R', RESOLVED_ON = SYSDATE, RESOLVED_BY = :me, RESOLUTION = :res" . $firstResponse, [':res' => $remarks]);
            $logId = hdLog($id, 'RESOLVE', $status, 'R', $remarks, false, $me);
            hdNotify([$raiser], $me, $t, 'Resolved',
                "Resolved by {$myName}. Please confirm and rate it, or reopen it if the problem is still there. It closes by itself after " . HD_AUTO_CLOSE_DAYS . " working days.",
                $remarks);
            $message = "Ticket resolved. The raiser is asked to confirm it.";
            break;

        case 'confirm':
            $rating = (int)($in['rating'] ?? 0);
            if ($rating < 1 || $rating > 5) {
                endQry();
                hdFail("Please rate the support from 1 to 5 stars.", 'rating');
            }
            $feedback = hdText($in['feedback'] ?? '', HD_FEEDBACK_MAX, 'feedback', 'feedback');
            $update("STATUS = 'C', CLOSED_ON = SYSDATE, CLOSED_BY = :me, RATING = :rating, FEEDBACK = :fb",
                [':rating' => (string)$rating, ':fb' => $feedback !== '' ? $feedback : null]);
            $logId = hdLog($id, 'CONFIRM', 'R', 'C', "Rated {$rating} of 5." . ($feedback !== '' ? " " . $feedback : ""), false, $me);
            hdNotify([$assignee, $manager], $me, $t, 'Closed', "{$myName} confirmed the resolution and rated it {$rating} of 5.", $feedback);
            $message = "Thank you. The ticket is closed.";
            break;

        case 'reopen':
            $newStatus = $assignee !== '' ? 'A' : 'N';
            $hours = HD_DUE_HOURS[(string)$t['PRIORITY']] ?? HD_DUE_HOURS['M'];
            $update("STATUS = :st, RESOLVED_ON = NULL, RESOLVED_BY = NULL, REOPEN_COUNT = REOPEN_COUNT + 1, DUE_ON = SYSDATE + :hours / 24",
                [':st' => $newStatus, ':hours' => (string)$hours]);
            $logId = hdLog($id, 'REOPEN', 'R', $newStatus, $remarks, false, $me);
            hdNotify([$assignee ?: $manager, $manager], $me, $t, 'Reopened', "{$myName} reopened the ticket: the problem is not solved.", $remarks);
            $message = "Ticket reopened.";
            break;

        case 'cancel':
            $update("STATUS = 'X', CLOSED_ON = SYSDATE, CLOSED_BY = :me", []);
            $logId = hdLog($id, 'CANCEL', $status, 'X', $remarks, false, $me);
            hdNotify([$assignee, $manager], $me, $t, 'Cancelled', "{$myName} cancelled the ticket. No action is needed.", $remarks);
            $message = "Ticket cancelled.";
            break;

        case 'transfer':
            $deskId = trim((string)($in['deskId'] ?? ''));
            $desks = array_column(hdDeskOptions(), 'label', 'value');
            if ($deskId === '' || $deskId === (string)$t['DESK_ID'] || !isset($desks[$deskId])) {
                endQry();
                hdFail("Please select the department to transfer it to.", 'deskId');
            }
            $hours = HD_DUE_HOURS[(string)$t['PRIORITY']] ?? HD_DUE_HOURS['M'];
            $update("STATUS = 'N', DESK_ID = :desk, ASSIGNED_TO = NULL, ASSIGNED_BY = NULL, ASSIGNED_ON = NULL"
                . ($managerReopen ? $reopenSet . ", DUE_ON = SYSDATE + :hours / 24" : ""),
                [':desk' => $deskId] + ($managerReopen ? [':hours' => (string)$hours] : []));
            $logId = hdLog($id, 'TRANSFER', $status, 'N', ($managerReopen ? "Reopened and transferred from " : "Transferred from ") . $t['DESK_NAME'] . " to " . $desks[$deskId] . ". " . $remarks, false, $me);
            $newDesk = singRec("SELECT MANAGER_CODE FROM EPT_HD_DESK WHERE ID = :d", [':d' => $deskId]);
            $t2 = $t;
            hdNotify([trim((string)($newDesk['MANAGER_CODE'] ?? ''))], $me, $t2, 'Transferred',
                "Transferred to your department by {$myName} (from " . $t['DESK_NAME'] . "). Please assign it.", $remarks);
            hdNotify([$raiser, $assignee], $me, $t, 'Transferred', "Your ticket was moved to the " . $desks[$deskId] . " helpdesk.", $remarks);
            $message = "Ticket transferred to " . $desks[$deskId] . ".";
            break;

        case 'priority':
            $priority = trim((string)($in['priority'] ?? ''));
            if (!isset(HD_DUE_HOURS[$priority])) {
                endQry();
                hdFail("Please select the priority.", 'priority');
            }
            if ($priority === (string)$t['PRIORITY']) {
                endQry();
                hdFail("The ticket already has this priority.", 'priority');
            }
            $update("PRIORITY = :pri, DUE_ON = RAISED_ON + :hours / 24", [':pri' => $priority, ':hours' => (string)HD_DUE_HOURS[$priority]]);
            $text = "Priority changed from " . masterDataLabel(MASTER_HD_PRIORITY, $t['PRIORITY']) . " to " . masterDataLabel(MASTER_HD_PRIORITY, $priority);
            $logId = hdLog($id, 'PRIORITY', null, null, $text . ($remarks !== '' ? ". " . $remarks : ""), false, $me);
            hdNotify([$assignee], $me, $t, 'Priority Changed', $text . " by {$myName}.", $remarks);
            $message = $text . ".";
            break;
    }

    $stored = hdStoreFiles($files, $id, $logId, $internal, $me);

    if (!endQry()) {
        throw new RuntimeException("helpdesk {$action} rolled back");
    }
    apiResponse(true, $message);
} catch (Throwable $e) {
    hdRemoveFiles($stored);
    error_log("helpdesk ticketAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Nothing was changed.", null, 500);
}
