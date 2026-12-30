<?php
/*
 * One helpdesk ticket for the popup.
 * Request:  POST { id }
 * Response: { ticket, history[], documents[], actions[], assignables[], desks[], priorities[] }
 * Internal notes and their files are left out for the raiser (hdIsDesk).
 */

require_once __DIR__ . "/hdCommon.php";

try {
    $me = (string)$empCode;
    hdAutoClose();
    $t = hdTicketFor(trim((string)($data['id'] ?? '')), $me);
    $roles = $t['_roles'];
    $desk = hdIsDesk($roles);
    $id = (string)$t['ID'];

    $history = array_map('plainRec', multiRec(
        "SELECT L.ID, L.ACTION, L.FROM_STATUS, L.TO_STATUS, L.REMARKS, L.INTERNAL, L.CREATED_BY,
                TO_CHAR(L.CREATED_ON, 'DD-Mon-YYYY HH24:MI') AS CREATED_TXT
           FROM EPT_HD_TICKET_LOG L
          WHERE L.TICKET_ID = :id" . ($desk ? "" : " AND L.INTERNAL = 'N'") . "
          ORDER BY L.CREATED_ON, L.ID",
        [':id' => $id]
    ) ?: []);

    $docs = array_map('plainRec', multiRec(
        "SELECT ID, LOG_ID, FILE_NAME, INTERNAL, CREATED_BY, TO_CHAR(CREATED_ON, 'DD-Mon-YYYY HH24:MI') AS CREATED_TXT
           FROM EPT_HD_TICKET_DOC
          WHERE TICKET_ID = :id AND STATUS = 'A'" . ($desk ? "" : " AND INTERNAL = 'N'") . "
          ORDER BY ID",
        [':id' => $id]
    ) ?: []);

    $actions = hdAllowedActions($t, $roles);
    $s = (string)$t['STATUS'];

    apiResponse(true, "Ticket loaded.", [
        'ticket' => [
            'id'            => $id,
            'no'            => hdNo($id),
            'title'         => (string)$t['TITLE'],
            'descrHtml'     => gpCleanHtml((string)$t['DESCR']),
            'desk'          => (string)$t['DESK_NAME'],
            'deskId'        => (string)$t['DESK_ID'],
            'category'      => $t['CATEGORY'] ? masterDataLabel(MASTER_HD_CATEGORY, $t['CATEGORY']) : '',
            'priority'      => (string)$t['PRIORITY'],
            'priorityText'  => masterDataLabel(MASTER_HD_PRIORITY, $t['PRIORITY']),
            'status'        => $s,
            'statusText'    => HD_STATUS[$s] ?? $s,
            'statusColor'   => HD_STATUS_COLOR[$s] ?? 'secondary',
            'raisedBy'      => hdName($t['RAISED_BY']),
            'raisedDept'    => (string)($t['RAISED_DEPT_NAME'] ?? ''),
            'raisedDesig'   => hdPosting($t['RAISED_BY'])[1],
            'raisedOn'      => (string)$t['RAISED_TXT'],
            'dueOn'         => (string)$t['DUE_TXT'],
            'overdue'       => $t['OVERDUE'] === 'Y',
            'manager'       => hdName($t['MANAGER_CODE']),
            'assignedTo'    => hdName($t['ASSIGNED_TO']),
            'assignedCode'  => $desk ? trim((string)$t['ASSIGNED_TO']) : '',
            'assignedOn'    => (string)$t['ASSIGNED_TXT'],
            'resolvedBy'    => hdName($t['RESOLVED_BY']),
            'resolvedOn'    => (string)$t['RESOLVED_TXT'],
            'resolution'    => (string)$t['RESOLUTION'],
            'autoCloseOn'   => $s === 'R' ? (string)$t['AUTO_CLOSE_TXT'] : '',
            'closedOn'      => (string)$t['CLOSED_TXT'],
            'closedBy'      => hdName($t['CLOSED_BY']),
            'rating'        => $t['RATING'] !== null && $t['RATING'] !== '' ? (int)$t['RATING'] : null,
            'feedback'      => (string)$t['FEEDBACK'],
            'reopenCount'   => (int)$t['REOPEN_COUNT'],
        ],
        'roles'     => $roles + ['desk' => $desk],
        'history'   => array_map(fn($h) => [
            'id'       => (string)$h['ID'],
            'action'   => (string)$h['ACTION'],
            'from'     => (string)$h['FROM_STATUS'],
            'to'       => (string)$h['TO_STATUS'],
            'toText'   => HD_STATUS[trim((string)$h['TO_STATUS'])] ?? '',
            'remarks'  => (string)$h['REMARKS'],
            'internal' => $h['INTERNAL'] === 'Y',
            'by'       => hdName($h['CREATED_BY']),
            'mine'     => trim((string)$h['CREATED_BY']) === $me,
            'on'       => (string)$h['CREATED_TXT'],
        ], $history),
        'documents' => array_map(fn($d) => [
            'id'       => (string)$d['ID'],
            'logId'    => (string)$d['LOG_ID'],
            'name'     => (string)$d['FILE_NAME'],
            'internal' => $d['INTERNAL'] === 'Y',
            'by'       => hdName($d['CREATED_BY']),
            'on'       => (string)$d['CREATED_TXT'],
        ], $docs),
        'actions'     => $actions,
        'assignables' => in_array('assign', $actions, true) ? hdAssignables((string)$t['DESK_ID']) : [],
        'desks'       => in_array('transfer', $actions, true)
            ? array_values(array_filter(hdDeskOptions(), fn($d) => $d['value'] !== (string)$t['DESK_ID'])) : [],
        'priorities'  => array_intersect(['priority', 'assign'], $actions) ? masterDataCodeOptions(MASTER_HD_PRIORITY) : [],
        'limits'      => ['remarks' => HD_REMARKS_MAX, 'feedback' => HD_FEEDBACK_MAX, 'files' => HD_DOC_MAX_FILES, 'fileMb' => 2],
    ]);
} catch (Throwable $e) {
    error_log("helpdesk getTicket: " . $e->getMessage());
    apiResponse(false, "Unable to load the ticket.", null, 500);
}
