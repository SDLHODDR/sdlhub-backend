<?php
/*
 * Stock Transfer - Site: actions on a New transfer.
 * Request:  POST { action: "deleteLine", id, lineId }   deletes a line (of this transfer only)
 *           POST { action: "send", id }                 Send For Authorization: needs lines; allocates the stock
 *                                                       (alloct_stock_bal, 'XFRX') and raises the "stock_transfer" task
 * Response: the transfer, as getStockTrf.php's { adj, lines }
 */

require_once __DIR__ . "/stockTrfCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppStfAccess($empCode, true);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $a = eppStfEditable($id, $site);

    if ($action === 'deleteLine') {
        eppStfLock($id);
        $b = [':p_id' => $id, ':p_line' => trim((string)($data['lineId'] ?? ''))];
        $n = eppTaskExec("DELETE FROM BCS_STOCK_TRANSFER_DET WHERE TRAN_ID = :p_id AND ID = :p_line", $b);
        if ($n < 1) {
            apiResponse(false, "This line isn't in the transfer any more.", eppStfLoad($id), 409);
        }
        eppStfTotal($id);
        $msg = "Line deleted.";
    } elseif ($action === 'send') {
        eppStfLock($id);
        if (!eppStfRawLines($id)) {
            apiResponse(false, "Please add the transfer's items first.", null, 400);
        }
        // As the old page: the task's description is the remark; then the stock is allocated.
        if (eppTaskRaise(EPP_STF_TASK, $id, trim((string)$a['REMARKS']), $empCode) === null) {
            apiResponse(false, "The \"" . EPP_STF_TASK . "\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        eppStfAlloc('alloc', $id, $site, (string)$a['DT_ISO']);
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_STOCK_TRANSFER SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id", $b);
        $msg = "Stock transfer {$id} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppStfLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("stockTrfAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
