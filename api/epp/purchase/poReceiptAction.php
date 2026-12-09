<?php
/*
 * Purchase Receipt actions.
 * Request:  POST { action: "send" | "deleteDoc", tranId, docId? }
 *   send:      New receipt with lots -> pending (task "po_receipt", grouped by the item series)
 *   deleteDoc: removes one of the receipt's documents (the invoice copy only while New)
 * Response: as getPoReceipt.php's { receipt, items, docs }
 */

require_once __DIR__ . "/prcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPrcAccess($empCode, true);
    $site = eppPoSite();
    $action = trim((string)($data['action'] ?? ''));
    $tranId = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $msg = '';
    $removeFile = '';

    if ($action === 'send') {
        $r = eppPrcEditable($tranId, $site);
        $has = multiRec("SELECT 1 AS X FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id AND ROWNUM = 1", [':p_id' => $tranId]);
        if (!$has) {
            apiResponse(false, "Please enter and save the received lots first.", null, 400);
        }
        if ($r['PO_STATUS'] !== 'O') {
            apiResponse(false, "Purchase order {$r['PURC_ORDER']} is no longer open.", null, 409);
        }
        eppPrcLock($tranId);
        $b = [':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_PO_RECEIPT SET STATUS = 'T' WHERE TRAN_ID = :p_id AND STATUS = 'N'", $b);
        $desc = trim((string)$r['PURC_ORDER']) . " - " . trim((string)$r['SUPP_CODE']) . " - " . trim((string)$r['SUPP_NAME']);
        $taskId = eppTaskRaise(EPP_PRC_TASK, $tranId, $desc, $empCode);
        if ($taskId === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The \"po_receipt\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $tb = [':p_g' => trim((string)$r['ITEM_SER']), ':p_id' => $taskId];
        eppTaskExec("UPDATE BCS_USER_TASKS SET TASK_GRP_DESC = :p_g WHERE ID = TO_NUMBER(:p_id)", $tb);
        $msg = "Receipt {$tranId} sent for authorization.";
    } elseif ($action === 'deleteDoc') {
        $r = eppPrcRow($tranId);
        if (!$r || trim((string)$r['SITE_CODE']) !== $site) {
            apiResponse(false, "Receipt {$tranId} wasn't found for the chosen company.", null, 404);
        }
        $docId = trim((string)($data['docId'] ?? ''));
        $doc = ctype_digit($docId) ? (multiRec(
            "SELECT ID, DOC_PATH, REF_ID FROM BCS_TRAN_DOC WHERE ID = TO_NUMBER(:p_d) AND TRAN_ID = :p_id AND TRAN_SER = 'P-RCP'",
            [':p_d' => $docId, ':p_id' => $tranId]
        )[0] ?? null) : null;
        if (!$doc) {
            apiResponse(false, "This document is no longer on the receipt.", null, 404);
        }
        if ((string)$doc['REF_ID'] === '' && $r['STATUS'] !== 'N') {
            apiResponse(false, "The invoice copy can only be removed while the receipt is New.", null, 409);
        }
        $b = [':p_d' => $docId];
        eppTaskExec("DELETE FROM BCS_TRAN_DOC WHERE ID = TO_NUMBER(:p_d)", $b);
        $removeFile = trim((string)$doc['DOC_PATH']);
        $msg = "Document removed.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);
    if ($removeFile !== '') {
        eppPrcDeleteFile($removeFile);
    }
    apiResponse(true, $msg, eppPrcLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("poReceiptAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
