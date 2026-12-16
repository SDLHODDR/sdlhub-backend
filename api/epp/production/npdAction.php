<?php
/*
 * NPD: publishes a product, or removes a stage / activity of a new one.
 * Request:  POST { id, action: "publish" }                       every activity owner gets one task; all of it becomes In Progress
 *           POST { id, action: "deleteStage" | "deleteActivity", itemId }
 * Response: { record }
 *
 * Only while the NPD is new (as before). A stage must have no activities, and an activity no progress and nothing that
 * depends on it (the old page left those rows behind).
 */

require_once __DIR__ . "/npdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNpdAccess($empCode);
    $action = trim((string)($data['action'] ?? ''));
    $itemId = trim((string)($data['itemId'] ?? ''));
    $record = eppNpdNeed(trim((string)($data['id'] ?? '')), $empCode);
    $id = $record['id'];
    $by = mb_substr(mb_strtoupper(trim($empCode)), 0, 10);

    if ($action === 'publish') {
        if ($record['status'] !== 'N') {
            apiResponse(false, "This NPD is already published.", null, 409);
        }
        if (!$record['canPublish']) {
            apiResponse(false, "Please add at least one activity before publishing.", null, 400);
        }
        $b = [':p_by' => $by, ':p_id' => $id];
        if (eppTaskExec("UPDATE BCS_NPD_SETUP SET STATUS = 'T', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id) AND NVL(STATUS, 'N') = 'N'", $b) !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This NPD was just published by someone else. Please reload.", null, 409);
        }
        eppTaskExec("UPDATE BCS_NPD_STAGES SET STATUS = 'T', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE NPD_ID = TO_NUMBER(:p_id)", $b);
        eppTaskExec("UPDATE BCS_NPD_ACTVT SET STATUS = 'T', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE NPD_ID = TO_NUMBER(:p_id)", $b);
        $owners = [];
        foreach ($record['stages'] as $s) {
            foreach ($s['activities'] as $a) {
                $owners = array_merge($owners, $a['owners']);
            }
        }
        $tasks = 0;
        foreach (array_unique($owners) as $o) {
            $tasks += eppNpdRaise($id, $record['label'], $o, $empCode) ? 1 : 0;
        }
        $msg = "NPD published. " . ($tasks === 1 ? "1 activity owner got a task." : "{$tasks} activity owners got a task.");
    } elseif ($action === 'deleteStage' || $action === 'deleteActivity') {
        $found = null;
        foreach ($record['stages'] as $s) {
            foreach ($action === 'deleteStage' ? [$s] : $s['activities'] as $x) {
                $found = $x['id'] === $itemId ? $x : $found;
            }
        }
        if (!$found) {
            apiResponse(false, "This row wasn't found. Please reload the page.", null, 404);
        }
        if (!$found['canDelete']) {
            apiResponse(false, $action === 'deleteStage'
                ? "A stage can be removed only while the NPD is new and the stage has no activities."
                : "An activity can be removed only while the NPD is new and nothing depends on it.", null, 403);
        }
        $b = [':p_id' => $itemId];
        // The conditions again, in the statement: something may have been added since.
        $sql = $action === 'deleteStage'
            ? "DELETE FROM BCS_NPD_STAGES S WHERE S.ID = TO_NUMBER(:p_id) AND NOT EXISTS (SELECT 1 FROM BCS_NPD_ACTVT A WHERE A.STG_ID = S.ID)"
            : "DELETE FROM BCS_NPD_ACTVT A WHERE A.ID = TO_NUMBER(:p_id)
                  AND NOT EXISTS (SELECT 1 FROM BCS_NPD_ACTVT D WHERE D.STG_ACTVT_DPND = A.ID)
                  AND NOT EXISTS (SELECT 1 FROM BCS_NPD_ACTVT_TRAN T WHERE T.ACTVT_ID = A.ID)";
        if (eppTaskExec($sql, $b) !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This row was just changed by someone else. Please reload.", null, 409);
        }
        $msg = $action === 'deleteStage' ? "Stage removed." : "Activity removed.";
    } else {
        apiResponse(false, "Invalid request.", null, 400);
    }
    eppNpdCommit();
    apiResponse(true, $msg, ['record' => eppNpdRecord($id, $empCode, true)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("npdAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
