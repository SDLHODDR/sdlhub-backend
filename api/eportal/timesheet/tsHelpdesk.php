<?php
/*
 * Helpdesk tickets in the Daily Timesheet.
 *
 * When the employee opens today's timesheet, every open Helpdesk ticket assigned to them
 * (Assigned, In Progress, Waiting for raiser) that is not in their timesheet yet is added as
 * a task: "HD000003 - <ticket title>", category Support, status In Progress, their usual
 * reporting manager, no project and no time (they fill those in). From then on it is an
 * ordinary task: carried forward each working day until they mark it Completed.
 *
 * "Not in their timesheet yet" = no task titled "HD000003 - ..." on a day since the ticket
 * was last assigned to them or reopened. So a ticket assigned again later, or reopened,
 * comes back as a new task; one already completed in this assignment does not.
 *
 * When the ticket is Resolved or Closed, its task is marked Completed by itself (tsCompleteHelpdeskTasks):
 * on the day it was resolved and any later day it was carried to, so it is not carried again.
 * A reopened ticket comes back as a new task (above).
 *
 * Needs tsCommon.php (tsExec, tsFindDay, tsManagerOptions, ...).
 */

require_once __DIR__ . "/../common/richText.php";   // gpHtmlText: plain text of the ticket description

const TS_HD_CATEGORY = 'SUPPORT';      // EPT_MASTER_DATA TIMESHEET_CATEGORY NAME (Other when missing)
const TS_HD_TASK_STATUS = 'P';         // In Progress
const TS_HD_OPEN = ['A', 'P', 'W'];    // ticket statuses the assignee is working on
const TS_HD_DONE = ['R', 'C'];         // Resolved, Closed: the ticket's task is Completed
const TS_HD_DONE_DAYS = 31;            // how far back tasks of done tickets are marked Completed

/* "HD000003": the ticket number shown in Helpdesk (hdNo). */
function tsHdNo($ticketId): string
{
    return 'HD' . str_pad((string)(int)$ticketId, 6, '0', STR_PAD_LEFT);
}

/* The ticket number at the start of a task title ("HD000003 - ..."), or "". */
function tsHdNoOfTitle($title): string
{
    return preg_match('/^(HD\d{6}) - /', (string)$title, $m) ? $m[1] : '';
}

/* ID of an active master row by its NAME, or null. */
function tsHdMasterId(string $category, string $name)
{
    foreach (masterDataRows($category) as $r) {
        if (strcasecmp((string)$r['NAME'], $name) === 0) {
            return (int)$r['ID'];
        }
    }
    return null;
}

/* Task description: who raised it, priority and due, then the ticket's own text (fits the column). */
function tsHdDescription(array $t): string
{
    $esc = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $raisedBy = trim((string)$t['RAISED_BY']);
    $raiser = guestIsCode($raisedBy) ? guestName($raisedBy) : trim((string)getEmpInfoByCode($raisedBy));
    $head = "Helpdesk ticket " . tsHdNo($t['ID']) . " (" . trim((string)$t['DESK_NAME']) . " helpdesk), raised by "
        . ($raiser !== '' ? $raiser : trim((string)$t['RAISED_BY'])) . " on " . $t['RAISED_TXT'] . "."
        . " Priority: " . masterDataLabel(MASTER_HD_PRIORITY, $t['PRIORITY']) . ($t['DUE_TXT'] ? ", due " . $t['DUE_TXT'] : "") . ".";

    $text = trim(gpHtmlText((string)($t['DESCR'] ?? '')));
    $room = TS_DESC_MAX - mb_strlen($head) - 1;
    if ($room < 20) {
        return '<p>' . $esc(mb_substr($head, 0, TS_DESC_MAX)) . '</p>';
    }
    if (mb_strlen($text) > $room) {
        $text = rtrim(mb_substr($text, 0, $room - 3)) . '...';
    }
    $html = '<p>' . $esc($head) . '</p>' . ($text !== '' ? '<p>' . nl2br($esc($text), false) . '</p>' : '');
    // Keep inside the column's bytes too (Marathi / Hindi text takes 3 bytes a letter).
    while (strlen($html) > TS_HTML_MAX_BYTES && $text !== '') {
        $text = rtrim(mb_substr($text, 0, (int)(mb_strlen($text) * 0.8))) . '...';
        $html = '<p>' . $esc($head) . '</p><p>' . nl2br($esc($text), false) . '</p>';
    }
    return $html;
}

/*
 * Adds the employee's open assigned tickets that are not in their timesheet yet to the
 * timesheet of $dateYmd (today). Commits its own changes. Returns the number of tasks added.
 * Never stops the page loading: a failure is logged and 0 returned.
 */
function tsAddHelpdeskTasks($empCode, $dateYmd)
{
    try {
        $tickets = multiRec(
            "SELECT T.ID, T.TITLE, T.DESCR, T.PRIORITY, T.RAISED_BY, D.DEPT_DESC AS DESK_NAME,
                    TO_CHAR(T.RAISED_ON, 'DD-Mon-YYYY HH24:MI') AS RAISED_TXT,
                    TO_CHAR(T.DUE_ON, 'DD-Mon-YYYY HH24:MI') AS DUE_TXT
               FROM EPT_HD_TICKET T
               JOIN EPT_HD_DESK K ON K.ID = T.DESK_ID
               JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = K.DEPT_ID
              WHERE T.ASSIGNED_TO = :EMP_CODE
                AND T.STATUS IN ('" . implode("', '", TS_HD_OPEN) . "')
                AND NOT EXISTS (
                      SELECT 1
                        FROM EPT_TIMESHEET_TASK X
                        JOIN EPT_TIMESHEET XH ON XH.ID = X.TS_ID
                       WHERE XH.EMP_CODE = :EMP_CODE
                         AND X.TASK_TITLE LIKE 'HD' || LPAD(T.ID, 6, '0') || ' - %'
                         AND XH.TS_DATE >= TRUNC(GREATEST(NVL(T.ASSIGNED_ON, T.RAISED_ON),
                               NVL((SELECT MAX(L.CREATED_ON) FROM EPT_HD_TICKET_LOG L
                                     WHERE L.TICKET_ID = T.ID AND L.ACTION = 'REOPEN'), T.RAISED_ON))))
              ORDER BY T.ID",
            [':EMP_CODE' => $empCode]
        ) ?: [];
        if (!$tickets) {
            return 0;
        }

        $day = tsFindDay($empCode, $dateYmd);
        if ($day && tsIsFinalStatus($day['STATUS'])) {
            return 0;
        }
        $categoryId = tsHdMasterId(MASTER_TIMESHEET_CATEGORY, TS_HD_CATEGORY) ?? tsHdMasterId(MASTER_TIMESHEET_CATEGORY, 'OTHER');
        if (!$categoryId || !masterDataIsActiveCode(MASTER_TASK_STATUS, TS_HD_TASK_STATUS)) {
            throw new RuntimeException("Timesheet master data missing: category " . TS_HD_CATEGORY . " / task status " . TS_HD_TASK_STATUS);
        }
        $reportTo = tsManagerOptions($empCode)['defaultCode'] ?: null;

        if (!$day) {
            tsExec(
                "INSERT INTO EPT_TIMESHEET (EMP_CODE, TS_DATE, STATUS, CREATED_BY, CREATED_ON)
                 VALUES (:EMP_CODE, TO_DATE(:TS_DATE, 'YYYY-MM-DD'), 'D', :EMP_CODE, SYSDATE)",
                [':EMP_CODE' => $empCode, ':TS_DATE' => $dateYmd]
            );
            $day = tsFindDay($empCode, $dateYmd);
        }

        $added = 0;
        foreach ($tickets as $t) {
            $added += tsExec(
                "INSERT INTO EPT_TIMESHEET_TASK
                    (TS_ID, PROJECT_ID, CATEGORY_ID, TASK_TITLE, TASK_DESC, TASK_STATUS, REPORT_TO, CREATED_BY, CREATED_ON)
                 VALUES (:TS_ID, NULL, :CATEGORY_ID, :TASK_TITLE, :TASK_DESC, :TASK_STATUS, :REPORT_TO, :EMP_CODE, SYSDATE)",
                [
                    ':TS_ID'       => $day['ID'],
                    ':CATEGORY_ID' => $categoryId,
                    ':TASK_TITLE'  => mb_substr(tsHdNo($t['ID']) . ' - ' . trim((string)$t['TITLE']), 0, TS_TITLE_MAX),
                    ':TASK_DESC'   => tsHdDescription($t),
                    ':TASK_STATUS' => TS_HD_TASK_STATUS,
                    ':REPORT_TO'   => $reportTo,
                    ':EMP_CODE'    => $empCode,
                ]
            );
        }
        if ($added > 0) {
            tsReopenDay($day['ID'], $empCode);   // a submitted day gets the new work: submit it again
        }
        tsCommit();
        return $added;
    } catch (Throwable $e) {
        tsRollback();
        logOracleError(["message" => $e->getMessage(), "file" => $e->getFile(), "line" => $e->getLine()], "timesheet");
        return 0;
    }
}

/*
 * Marks Completed the employee's Helpdesk tasks whose ticket is now Resolved or Closed, on every
 * day since the ticket was resolved (closed, when it was closed without being resolved), up to
 * $todayYmd. Run before carry forward, so a ticket resolved on the last working day is not carried
 * into today. Approved / Rejected days are not changed; a Submitted day keeps its status (this
 * is not the employee's own change). Only the last TS_HD_DONE_DAYS days are looked at.
 * Commits its own changes. Returns [date YYYY-MM-DD => tasks marked]. Never stops the page: a
 * failure is logged and [] returned.
 */
function tsCompleteHelpdeskTasks($empCode, $todayYmd)
{
    try {
        $rows = multiRec(
            "SELECT T.ID, TO_CHAR(H.TS_DATE, 'YYYY-MM-DD') AS TS_DAY
               FROM EPT_TIMESHEET_TASK T
               JOIN EPT_TIMESHEET H ON H.ID = T.TS_ID
              WHERE H.EMP_CODE = :EMP_CODE
                AND H.STATUS IN ('D', 'S')
                AND H.TS_DATE BETWEEN TO_DATE(:TODAY, 'YYYY-MM-DD') - " . TS_HD_DONE_DAYS . " AND TO_DATE(:TODAY, 'YYYY-MM-DD')
                AND T.TASK_STATUS <> '" . TS_TASK_COMPLETED . "'
                AND T.TASK_TITLE LIKE 'HD%'
                AND EXISTS (SELECT 1 FROM EPT_HD_TICKET K
                             WHERE SUBSTR(T.TASK_TITLE, 1, 11) = 'HD' || LPAD(K.ID, 6, '0') || ' - '
                               AND K.STATUS IN ('" . implode("', '", TS_HD_DONE) . "')
                               AND TRUNC(NVL(K.RESOLVED_ON, K.CLOSED_ON)) <= H.TS_DATE)",
            [':EMP_CODE' => $empCode, ':TODAY' => $todayYmd]
        ) ?: [];
        if (!$rows) {
            return [];
        }
        $done = [];
        foreach ($rows as $r) {
            $n = tsExec(
                "UPDATE EPT_TIMESHEET_TASK SET TASK_STATUS = :DONE, CHG_BY = 'SYSTEM', CHG_ON = SYSDATE
                  WHERE ID = :ID AND TASK_STATUS <> :DONE",
                [':ID' => $r['ID'], ':DONE' => TS_TASK_COMPLETED]
            );
            if ($n > 0) {
                $done[$r['TS_DAY']] = ($done[$r['TS_DAY']] ?? 0) + $n;
            }
        }
        tsCommit();
        return $done;
    } catch (Throwable $e) {
        tsRollback();
        logOracleError(["message" => $e->getMessage(), "file" => $e->getFile(), "line" => $e->getLine()], "timesheet");
        return [];
    }
}

/*
 * Why a task can't be deleted, or ": the first task of an open ticket still assigned to the
 * employee (it would only be added again). Carried copies can be deleted (stops carrying).
 */
function tsHdDeleteBlock($empCode, $title, $carriedFrom): string
{
    $no = tsHdNoOfTitle($title);
    if ($no === '' || (string)$carriedFrom !== '') {
        return '';
    }
    $open = multiRec(
        "SELECT 1 AS Y FROM EPT_HD_TICKET
          WHERE ID = :ID AND ASSIGNED_TO = :EMP_CODE AND STATUS IN ('" . implode("', '", TS_HD_OPEN) . "')",
        [':ID' => (int)substr($no, 2), ':EMP_CODE' => $empCode]
    );
    return $open
        ? "This task is Helpdesk ticket {$no}, which is assigned to you and still open. Update its status instead (In Progress / On Hold), "
          . "or mark it Completed when the work is done."
        : '';
}
