<?php
/*
 * One day of the logged-in employee's timesheet.
 * Request:  { "date": "YYYY-MM-DD" }
 * Response: { date, editable, lockReason, carried, helpdeskAdded, helpdeskDone, day, tasks[], projects[], categories[], statuses[] }
 */

require_once __DIR__ . "/tsCommon.php";
require_once __DIR__ . "/tsHelpdesk.php";   // open Helpdesk tickets assigned to the employee

try {
    $date = tsRequestDate($data['date'] ?? '');

    // Helpdesk tasks of tickets now Resolved / Closed are marked Completed first (so they are not carried).
    $helpdeskDone = tsCompleteHelpdeskTasks($empCode, tsNow()->format('Y-m-d'))[$date] ?? 0;
    // Today's timesheet picks up the unfinished (In Progress / On Hold) tasks of the last working day.
    $carried = tsDateLockReason($date) === "" ? tsCarryForward($empCode, $date) : 0;
    // Today's timesheet also gets the open Helpdesk tickets assigned to the employee (tsHelpdesk.php).
    $helpdeskAdded = $date === tsNow()->format('Y-m-d') ? tsAddHelpdeskTasks($empCode, $date) : 0;

    $day = tsFindDay($empCode, $date);

    $tasks = [];
    if ($day) {
        $tasks = multiRec(
            "SELECT T.ID, T.CATEGORY_ID, C.DISPLAY_VALUE AS CAT_DESC, T.PROJECT_ID, P.DISPLAY_VALUE AS PROJ_DESC, T.TASK_TITLE, T.TASK_DESC,
                    T.TASK_STATUS, T.REMARKS, T.DOC_NAME, T.REPORT_TO, T.TIME_MINUTES,
                    TRIM(M.EMP_FNAME || ' ' || M.EMP_LNAME) AS REPORT_TO_NAME,
                    T.CARRIED_FROM,
                    (SELECT TO_CHAR(SH.TS_DATE, 'YYYY-MM-DD')
                       FROM EPT_TIMESHEET_TASK ST JOIN EPT_TIMESHEET SH ON SH.ID = ST.TS_ID
                      WHERE ST.ID = T.CARRIED_FROM) AS CARRIED_FROM_DATE
               FROM EPT_TIMESHEET_TASK T
               JOIN EPT_MASTER_DATA C ON C.ID = T.CATEGORY_ID
               LEFT JOIN EPT_BCS_EMPLOYEE M ON M.EMP_CODE = T.REPORT_TO
               LEFT JOIN EPT_MASTER_DATA P ON P.ID = T.PROJECT_ID
              WHERE T.TS_ID = :TS_ID
              ORDER BY T.ID",
            [':TS_ID' => $day['ID']]
        );
    }

    $status = $day['STATUS'] ?? 'D';
    $lockReason = tsDateLockReason($date);
    if ($lockReason === "" && tsIsFinalStatus($status)) {
        $lockReason = "This timesheet is " . strtolower(TS_DAY_STATUS[$status]) . " and can no longer be changed.";
    }

    apiResponse(true, "Timesheet loaded.", [
        "date"       => $date,
        "editable"   => $lockReason === "",
        "lockReason" => $lockReason,
        "cutoff"     => tsCutoffLabel($date),
        "carried"    => $carried,
        "helpdeskAdded" => $helpdeskAdded,
        "helpdeskDone" => $helpdeskDone,
        "totalTime"  => tsTimeText(array_sum(array_map(fn($t) => (int)$t['TIME_MINUTES'], $tasks))),
        "day"        => $day ? [
            "id"          => (int)$day['ID'],
            "status"      => $status,
            "statusText"  => TS_DAY_STATUS[$status] ?? $status,
            "submittedOn" => $day['SUBMITTED_ON'],
            "authRemarks" => $day['AUTH_REMARKS'],
        ] : null,
        "tasks" => array_map(fn($t) => [
            "id"             => (int)$t['ID'],
            "categoryId"     => (int)$t['CATEGORY_ID'],
            "category"       => $t['CAT_DESC'],
            "title"          => $t['TASK_TITLE'],
            "projectId"      => $t['PROJECT_ID'] !== null ? (int)$t['PROJECT_ID'] : "",
            "project"        => $t['PROJ_DESC'] ?? "",
            // Formatted text: cleaned HTML (editor / popup) and plain text (table, tooltip).
            "description"    => tsCleanHtml($t['TASK_DESC'] ?? ""),
            "descriptionText" => tsHtmlText(tsCleanHtml($t['TASK_DESC'] ?? "")),
            "taskStatus"     => $t['TASK_STATUS'],
            // Time taken in minutes; null when not entered yet (older and carried-forward tasks).
            "timeMinutes"    => (int)$t['TIME_MINUTES'] > 0 ? (int)$t['TIME_MINUTES'] : null,
            "timeText"       => tsTimeText($t['TIME_MINUTES']),
            "taskStatusText" => masterDataLabel(MASTER_TASK_STATUS, $t['TASK_STATUS']),
            "remarks"        => tsCleanHtml($t['REMARKS'] ?? ""),
            "remarksText"    => tsHtmlText(tsCleanHtml($t['REMARKS'] ?? "")),
            "documentName"   => $t['DOC_NAME'] ?? "",
            "reportTo"       => $t['REPORT_TO'] ?? "",
            "reportToName"   => $t['REPORT_TO_NAME'] ?? "",
            // Carried forward from an earlier day's In Progress / On Hold task (can't be deleted).
            "carriedFrom"     => (string)($t['CARRIED_FROM'] ?? '') !== '' ? (int)$t['CARRIED_FROM'] : null,
            "carriedFromDate" => $t['CARRIED_FROM_DATE'] ?? "",
            // "HD000003" when the task is a Helpdesk ticket (title "HD000003 - ..."), else "".
            "helpdeskNo"      => tsHdNoOfTitle($t['TASK_TITLE']),
        ], $tasks),
        "projects"   => masterDataOptions(MASTER_PROJECT),
        "categories" => masterDataOptions(MASTER_TIMESHEET_CATEGORY),
        "statuses"   => masterDataCodeOptions(MASTER_TASK_STATUS),
    ]);
} catch (Throwable $e) {
    tsFail($e, "Unable to load the timesheet.");
}
