<?php
/*
 * Deletes one task (and its document) from the employee's Draft timesheet day.
 * A day left with no tasks is removed too.
 *
 * Request: { "id": taskId }
 */

require_once __DIR__ . "/tsCommon.php";
require_once __DIR__ . "/tsHelpdesk.php";

try {
    $taskId = (int)($data['id'] ?? 0);

    if ($taskId <= 0) {
        apiResponse(false, "Task not found.", null, 400);
    }

    // The task must belong to this employee.
    $rows = multiRec(
        "SELECT H.ID AS TS_ID, H.STATUS, TO_CHAR(H.TS_DATE, 'YYYY-MM-DD') AS TS_DATE, T.DOC_PATH, T.CARRIED_FROM, T.TASK_TITLE
           FROM EPT_TIMESHEET_TASK T
           JOIN EPT_TIMESHEET H ON H.ID = T.TS_ID
          WHERE T.ID = :ID AND H.EMP_CODE = :EMP_CODE",
        [':ID' => $taskId, ':EMP_CODE' => $empCode]
    );

    if (!$rows) {
        apiResponse(false, "Task not found.", null, 404);
    }

    $day = $rows[0];

    if (tsIsFinalStatus($day['STATUS'])) {
        apiResponse(false, "This timesheet is already " . strtolower(TS_DAY_STATUS[$day['STATUS']]) . " and can no longer be changed.", null, 400);
    }

    $lockReason = tsDateLockReason($day['TS_DATE']);
    if ($lockReason !== "") {
        apiResponse(false, $lockReason, null, 400);
    }

    // An open Helpdesk ticket's task would only be added again (tsHelpdesk.php).
    $helpdeskBlock = tsHdDeleteBlock($empCode, $day['TASK_TITLE'], $day['CARRIED_FROM'] ?? '');
    if ($helpdeskBlock !== "") {
        apiResponse(false, $helpdeskBlock, null, 400);
    }

    // Deleting a carried-forward task drops it: the earlier task it came from is not carried again.
    $wasCarried = (string)($day['CARRIED_FROM'] ?? '') !== '';
    if ($wasCarried) {
        tsExec(
            "UPDATE EPT_TIMESHEET_TASK SET CARRY_STOPPED = 'Y' WHERE ID = :SRC_ID",
            [':SRC_ID' => (int)$day['CARRIED_FROM']]
        );
    }

    tsExec("DELETE FROM EPT_TIMESHEET_TASK WHERE ID = :ID", [':ID' => $taskId]);

    $left = multiRec("SELECT COUNT(*) AS N FROM EPT_TIMESHEET_TASK WHERE TS_ID = :TS_ID", [':TS_ID' => $day['TS_ID']]);
    if ((int)($left[0]['N'] ?? 0) === 0) {
        // No tasks left: the day goes too (Draft or Submitted).
        tsExec("DELETE FROM EPT_TIMESHEET WHERE ID = :TS_ID AND STATUS IN ('D', 'S')", [':TS_ID' => $day['TS_ID']]);
    } else {
        tsReopenDay($day['TS_ID'], $empCode);
    }

    tsCommit();
    tsDeleteDocumentFile($day['DOC_PATH'] ?? '');

    $message = "Task deleted successfully." . ($wasCarried ? " It will no longer be carried forward." : "");
    if ($day['STATUS'] === 'S' && (int)($left[0]['N'] ?? 0) > 0) {
        $message .= " Please submit the timesheet again before " . tsCutoffLabel($day['TS_DATE']) . ".";
    }
    apiResponse(true, $message);
} catch (Throwable $e) {
    tsFail($e, "Unable to delete the task.");
}
