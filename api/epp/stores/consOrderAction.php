<?php
/*
 * Consumption Order: actions on a New order.
 * Request:  POST { action: "deleteLine", no, id }   deletes a line
 *           POST { action: "send", no }             Send For Authorization (task "co_auth"): needs lines
 * Response: the order, as getConsOrder.php's { order, lines }
 */

require_once __DIR__ . "/consOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCoAccess($empCode, true);
    $site = eppCoSite();
    $action = (string)($data['action'] ?? '');
    $no = mb_strtoupper(trim((string)($data['no'] ?? '')));
    $co = eppCoEditable($no, $site);

    if ($action === 'deleteLine') {
        $id = trim((string)($data['id'] ?? ''));
        eppCoLock($no);
        $b = [':p_no' => $no, ':p_id' => $id];
        if (eppTaskExec("DELETE FROM BCS_CONS_ORDER_DETAILS WHERE CONS_ORDER = :p_no AND ID = :p_id", $b) < 1) {
            apiResponse(false, "This line isn't in the consumption order any more.", eppCoLoad($no), 409);
        }
        $msg = "Item deleted.";
    } elseif ($action === 'send') {
        eppCoLock($no);
        if (!eppCoLines($no)) {
            apiResponse(false, "Please add the consumption order's items first.", null, 400);
        }
        // As the old page: the remark.
        $taskId = eppTaskRaise(EPP_CO_TASK, $no, trim((string)$co['REMARKS']), $empCode);
        if ($taskId === null) {
            apiResponse(false, "The \"co_auth\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_no' => $no, ':p_task' => $taskId];
        eppTaskExec(
            "UPDATE BCS_CONS_ORDER SET STATUS = 'T', STATUS_DATE = SYSDATE, TASK_ID = TO_NUMBER(:p_task) WHERE CONS_ORDER = :p_no",
            $b
        );
        $msg = "Consumption order {$no} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppCoLoad($no));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("consOrderAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
