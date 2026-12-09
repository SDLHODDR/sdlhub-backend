<?php
/*
 * GRN Return actions.
 * Request:  POST { action: "deleteLine" | "reload" | "send", tranId, id? }
 *   reload: the receipt's lots again (full quantity), replacing the return's
 *   send:   the stock at the approved location must cover each item's quantity
 * Response: as getGrnReturn.php's { ret, lines, grns }
 */

require_once __DIR__ . "/grnRetCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppGrtAccess($empCode, true);
    $site = eppPoSite();
    $action = trim((string)($data['action'] ?? ''));
    $tranId = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $r = eppGrtEditable($tranId, $site);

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
    } elseif ($action === 'reload') {
        eppPrtLock($tranId);
        $bad = eppGrtCopyLots($tranId, trim((string)$r['TRAN_ID_REF']), trim((string)$r['PURC_ORDER']), (string)$r['TRAN_ISO'], $empCode);
        if ($bad !== null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "Unable to work out the tax for {$bad}. Nothing was changed.", null, 400);
        }
        $msg = "Items of receipt " . trim((string)$r['TRAN_ID_REF']) . " loaded again.";
    } elseif ($action === 'send') {
        $check = eppGrtStockCheck($tranId, $site);
        if (!$check) {
            apiResponse(false, "There are no items to return.", null, 400);
        }
        foreach ($check as $item => [$qty, $stock]) {
            if ($stock !== null && (float)$qty > (float)$stock) {
                apiResponse(false, "{$item}: the return quantity ({$qty}) is more than the stock at the approved location ({$stock}).", null, 400);
            }
        }
        eppPrtLock($tranId);
        $b = [':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_PO_RECEIPT SET STATUS = 'T' WHERE TRAN_ID = :p_id AND STATUS = 'N'", $b);
        $ser = trim((string)(multiRec("SELECT ITEM_SER FROM BCS_PURCHASE_ORDER WHERE PURC_ORDER = :p_po", [':p_po' => trim((string)$r['PURC_ORDER'])])[0]['ITEM_SER'] ?? ''));
        $taskId = eppTaskRaise(EPP_GRT_TASK, $tranId, trim((string)$r['PURC_ORDER']) . ' - ' . trim((string)$r['SUPP_NAME']), $empCode);
        if ($taskId === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The \"grn_return\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $tb = [':p_g' => $ser, ':p_id' => $taskId];
        eppTaskExec("UPDATE BCS_USER_TASKS SET TASK_GRP_DESC = :p_g WHERE ID = TO_NUMBER(:p_id)", $tb);
        $msg = "GRN return {$tranId} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppGrtLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("grnReturnAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
