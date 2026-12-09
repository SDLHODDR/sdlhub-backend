<?php
/*
 * Purchase Return actions.
 * Request:  POST { action: "deleteLine" | "send", tranId, id? }
 * Response: as getPoReturn.php's { ret, lines, grns, lots }
 */

require_once __DIR__ . "/pretCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPrtAccess($empCode, true);
    $site = eppPoSite();
    $action = trim((string)($data['action'] ?? ''));
    $tranId = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $r = eppPrtEditable($tranId, $site);

    if ($action === 'deleteLine') {
        $id = trim((string)($data['id'] ?? ''));
        eppPrtLock($tranId);
        $b = [':p_d' => $id, ':p_id' => $tranId];
        if (!ctype_digit($id) || eppTaskExec("DELETE FROM BCS_PO_RECEIPT_DETAILS WHERE ID = TO_NUMBER(:p_d) AND TRAN_ID = :p_id", $b) < 1) {
            apiResponse(false, "This item is no longer on the return.", null, 409);
        }
        $b = [':p_d' => $id, ':p_id' => $tranId];
        eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id AND TAX_ON = :p_d", $b);
        eppPrtUpdateTotals($tranId);
        $msg = "Item removed.";
    } elseif ($action === 'send') {
        $lines = multiRec("SELECT 1 AS X FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id AND ROWNUM = 1", [':p_id' => $tranId]);
        if (!$lines) {
            apiResponse(false, "Please add the items to return first.", null, 400);
        }
        eppPrtLock($tranId);
        $b = [':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_PO_RECEIPT SET STATUS = 'T' WHERE TRAN_ID = :p_id AND STATUS = 'N'", $b);
        $ser = trim((string)(multiRec("SELECT ITEM_SER FROM BCS_PURCHASE_ORDER WHERE PURC_ORDER = :p_po", [':p_po' => trim((string)$r['PURC_ORDER'])])[0]['ITEM_SER'] ?? ''));
        $taskId = eppTaskRaise(EPP_PRT_TASK, $tranId, trim((string)$r['PURC_ORDER']) . ' - ' . trim((string)$r['SUPP_NAME']), $empCode);
        if ($taskId === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The \"po_return\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $tb = [':p_g' => $ser, ':p_id' => $taskId];
        eppTaskExec("UPDATE BCS_USER_TASKS SET TASK_GRP_DESC = :p_g WHERE ID = TO_NUMBER(:p_id)", $tb);
        $msg = "Return {$tranId} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppPrtLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("poReturnAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
