<?php
/*
 * DMS Transaction: Assign Task / Close Transaction (old project_mst_sv.php?assignAuth / tranSubmit).
 * Request:  POST { id, action: "assign" | "close" }
 * Response: the run reloaded
 *
 * assign: every planned stage with no dependency gets a "project_tran_task" task for its
 *         employee (stage In Progress); the run becomes T.
 * close:  (the DMS owner, run T) the DMS's next execution date moves on by its frequency,
 *         the run and its open stages are closed with their tasks.
 */

require_once __DIR__ . "/dmsCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_DMS_TRAN_PROC, EPP_DMS_TRAN_SCREEN, null, true);

try {
    eppDmsContext();
    $id = trim((string)($data['id'] ?? ''));
    $action = trim((string)($data['action'] ?? ''));
    $record = eppDmsTranRecord($id, $empCode);
    if (!$record) {
        apiResponse(false, "This DMS transaction was not found.", null, 404);
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 20);

    if ($action === 'assign') {
        if (!$record['canAssign']) {
            apiResponse(false, "Please save the stage plan first; tasks can be assigned once, while the transaction is new.", null, 409);
        }
        $lock = [':p_id' => $id];
        if (eppItemExec("UPDATE BCS_PROJ_TRAN SET STATUS = 'T' WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'N'", $lock) !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This transaction was just changed by someone else. Please reload.", null, 409);
        }
        $rows = multiRec(
            "SELECT ID, EMP_CODE_ASS, STAG_LABEL FROM BCS_PROJ_TRAN_DET
              WHERE PROJ_TRAN_ID = TO_NUMBER(:p_id) AND STAG_DEPD_ID IS NULL ORDER BY ID",
            [':p_id' => $id]
        ) ?: [];
        foreach ($rows as $r) {
            $taskId = eppTaskRaise(EPP_DMS_TASK, (string)$r['ID'], $record['remarks'] . ' - ' . eppDmsStr($r['STAG_LABEL']), $empCode);
            if ($taskId === null) {
                oci_rollback($sql___func___con);
                apiResponse(false, "The DMS task isn't set up in EPP. Please contact the administrator.", null, 500);
            }
            $b = [':p_for' => (string)$r['EMP_CODE_ASS'], ':p_id' => $taskId];
            eppTaskExec("UPDATE BCS_USER_TASKS SET EMP_CODE_FOR = :p_for WHERE ID = TO_NUMBER(:p_id)", $b);
            eppTaskExec(
                "UPDATE BCS_USER_TASKS_LOG SET EMP_CODE_FOR = :p_for
                  WHERE ID = (SELECT MAX(ID) FROM BCS_USER_TASKS_LOG WHERE USER_TASKID = TO_NUMBER(:p_id))",
                $b
            );
            $b = [':p_task' => $taskId, ':p_det' => (string)$r['ID']];
            eppTaskExec("UPDATE BCS_PROJ_TRAN_DET SET STATUS = 'P', TASK_ID = TO_NUMBER(:p_task) WHERE ID = TO_NUMBER(:p_det)", $b);
        }
        $msg = "Tasks assigned.";
    } elseif ($action === 'close') {
        if (!$record['canClose']) {
            apiResponse(false, "Only the DMS owner can close the transaction, once its tasks are assigned.", null, 403);
        }
        $lock = [':p_id' => $id];
        if (eppItemExec("UPDATE BCS_PROJ_TRAN SET STATUS = 'C' WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'T'", $lock) !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This transaction was just changed by someone else. Please reload.", null, 409);
        }
        $b = [':p_proj' => $record['projId']];
        eppItemExec("UPDATE BCS_PROJ_SETUP SET NEXT_EXEC = NEXT_EXEC + NVL(FREQ_DAYS, 0) WHERE ID = TO_NUMBER(:p_proj)", $b);

        // Open stage tasks are closed too (as the old taskUpdate('C')).
        $open = multiRec(
            "SELECT T.ID, T.TASK_ID, T.TRAN_CODE, T.SITE_CODE FROM BCS_PROJ_TRAN_DET D JOIN BCS_USER_TASKS T ON T.ID = D.TASK_ID
              WHERE D.PROJ_TRAN_ID = TO_NUMBER(:p_id) AND D.STATUS = 'P' AND T.STATUS = 'O'",
            [':p_id' => $id]
        ) ?: [];
        foreach ($open as $t) {
            $b = [':p_by' => $by, ':p_ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 100), ':p_id' => (string)$t['ID']];
            eppTaskExec(
                "UPDATE BCS_USER_TASKS SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE, REMARKS = NULL, IP_ADDR = :p_ip WHERE ID = TO_NUMBER(:p_id)",
                $b
            );
            eppTaskLog((string)$t['ID'], (string)$t['TASK_ID'], (string)$t['TRAN_CODE'], (string)($t['SITE_CODE'] ?? eppTaskSite()), 'C', null, $empCode);
        }
        $b = [':p_id' => $id];
        eppItemExec("UPDATE BCS_PROJ_TRAN_DET SET STATUS = 'C' WHERE PROJ_TRAN_ID = TO_NUMBER(:p_id) AND STATUS = 'P'", $b);
        $msg = "Transaction closed.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppDmsTranRecord($id, $empCode));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("dmsTranAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
