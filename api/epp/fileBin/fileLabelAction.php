<?php
/*
 * File Label actions:
 *   POST { action: "deleteFile", id }   a file without associate files (marked Deleted, as before)
 *   POST { action: "closeFile",  id }   a file whose associate files are all closed
 *   POST { action: "deleteDet",  id }   a New associate file (removed, with its holder row)
 *   POST { action: "sendDet",    id }   a New associate file: sent for authorization (task "file_label")
 */

require_once __DIR__ . "/fileLabelCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppFlbAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);

    if ($action === 'deleteFile' || $action === 'closeFile') {
        $file = eppFlbOwnFile($empCode, $id);
        eppFlbRequireActive($file);
        $c = multiRec(
            "SELECT COUNT(*) AS N, SUM(CASE WHEN TO_DATE IS NULL THEN 1 ELSE 0 END) AS OPEN_N
               FROM BCS_FILE_DET WHERE FILE_ID = TO_NUMBER(:p_id)",
            [':p_id' => $id]
        )[0] ?? [];
        $count = (int)($c['N'] ?? 0);
        if ($action === 'deleteFile' && $count > 0) {
            apiResponse(false, "File {$file['FILE_NO']} has associate files and can't be deleted.", null, 409);
        }
        if ($action === 'closeFile' && ($count === 0 || (int)($c['OPEN_N'] ?? 0) > 0)) {
            apiResponse(false, $count === 0
                ? "File {$file['FILE_NO']} has no associate files to close."
                : "Close all associate files of file {$file['FILE_NO']} first.", null, 409);
        }
        $status = $action === 'deleteFile' ? 'D' : 'C';
        eppFlbExec(
            "UPDATE BCS_FILE_LABEL SET STATUS = :p_st, STATUS_DATE = SYSDATE, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'A'",
            [':p_st' => $status, ':p_by' => $by, ':p_id' => $id]
        );
        oci_commit($sql___func___con);
        apiResponse(true, "File {$file['FILE_NO']} " . ($status === 'D' ? 'deleted.' : 'closed.'));
    }

    if ($action === 'deleteDet' || $action === 'sendDet') {
        $det = eppFlbOwnDet($empCode, $id);
        eppFlbRequireActive($det['FILE']);
        $no = $det['FILE']['FILE_NO'] . '/' . $det['FILE_SEQ'];
        if ($det['STATUS'] !== 'N') {
            apiResponse(false, "Associate file {$no} was already sent for authorization.", null, 409);
        }
        if ($action === 'deleteDet') {
            $b = [':p_id' => $id];
            eppFlbExec("DELETE FROM BCS_FILE_OWNER WHERE DET_ID = TO_NUMBER(:p_id)", $b);
            eppFlbExec("DELETE FROM BCS_FILE_DET WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'N'", $b);
            oci_commit($sql___func___con);
            apiResponse(true, "Associate file {$no} deleted.");
        }
        $taskId = eppTaskRaise(EPP_FLB_TASK, $id, trim($det['FILE']['FILE_NAME']) . ', Associate File No : ' . $no, $empCode);
        if ($taskId === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The File Label authorization isn't set up. Please contact IT.", null, 500);
        }
        eppFlbExec(
            "UPDATE BCS_FILE_DET SET STATUS = 'T', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'N'",
            [':p_by' => $by, ':p_id' => $id]
        );
        oci_commit($sql___func___con);
        apiResponse(true, "Associate file {$no} sent for authorization.");
    }

    apiResponse(false, "Invalid action.", null, 400);
} catch (Throwable $e) {
    if (isset($sql___func___con)) oci_rollback($sql___func___con);
    error_log("fileLabelAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
