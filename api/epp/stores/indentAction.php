<?php
/*
 * Indent: actions on a New indent.
 * Request:  POST { action: "deleteLine", ind, id }   deletes a line
 *           POST { action: "send", ind }             Send For Authorization (task "indent"): needs lines
 * Response: the indent, as getIndent.php's { indent, lines }
 */

require_once __DIR__ . "/indentCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppIndAccess($empCode, true);
    $site = eppIndSite();
    $action = (string)($data['action'] ?? '');
    $indNo = mb_strtoupper(trim((string)($data['ind'] ?? '')));
    $ind = eppIndEditable($indNo, $site);

    if ($action === 'deleteLine') {
        $id = trim((string)($data['id'] ?? ''));
        eppIndLock($indNo);
        $b = [':p_ind' => $indNo, ':p_id' => $id];
        if (eppTaskExec("DELETE FROM BCS_INDENT_DETAILS WHERE IND_NO = :p_ind AND ID = :p_id", $b) < 1) {
            apiResponse(false, "This line isn't in the indent any more.", eppIndLoad($indNo), 409);
        }
        $msg = "Item deleted.";
    } elseif ($action === 'send') {
        eppIndLock($indNo);
        if (!eppIndLines($indNo)) {
            apiResponse(false, "Please add the indent's items first.", null, 400);
        }
        // As the old page: "<department> - <item series>".
        $desc = trim((string)($ind['DEPT_DESCR'] ?? '')) . ' - ' . (trim((string)($ind['SER_DESCR'] ?? '')) ?: trim((string)$ind['ITEM_SER']));
        if (eppTaskRaise(EPP_IND_TASK, $indNo, $desc, $empCode) === null) {
            apiResponse(false, "The \"indent\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_ind' => $indNo];
        eppTaskExec("UPDATE BCS_INDENT SET STATUS = 'T', STATUS_DATE = SYSDATE WHERE IND_NO = :p_ind", $b);
        $msg = "Indent {$indNo} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppIndLoad($indNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("indentAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
