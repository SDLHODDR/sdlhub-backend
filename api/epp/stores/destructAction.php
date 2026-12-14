<?php
/*
 * Destruction Stock: actions on a New destruction.
 * Request:  POST { action: "deleteLine", id, itemCode, lot, bin }   deletes a lot line (of this destruction only)
 *           POST { action: "send", id }                            Send For Authorization: needs lines; raises the
 *                                                                   "stock_destruction" task (no stock is allocated, as before)
 * Response: the destruction, as getDestruct.php's { adj, lines }
 */

require_once __DIR__ . "/destructCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSdsAccess($empCode, true);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $a = eppSdsEditable($id, $site);

    if ($action === 'deleteLine') {
        eppSdsLock($id);
        $b = [
            ':p_id' => $id, ':p_item' => mb_strtoupper(trim((string)($data['itemCode'] ?? ''))),
            ':p_lot' => trim((string)($data['lot'] ?? '')), ':p_bin' => trim((string)($data['bin'] ?? '')) ?: 'NA',
        ];
        $n = eppTaskExec(
            "DELETE FROM BCS_STOCK_DESTRUCT_DETAILS
              WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item AND LOT_NO = :p_lot AND NVL(BIN_NO, 'NA') = :p_bin",
            $b
        );
        if ($n < 1) {
            apiResponse(false, "This line isn't in the destruction any more.", eppSdsLoad($id), 409);
        }
        $msg = "Line deleted.";
    } elseif ($action === 'send') {
        eppSdsLock($id);
        if (!eppSdsRawLines($id)) {
            apiResponse(false, "Please add the destruction's items first.", null, 400);
        }
        // As the old page: the task's description is the remark.
        if (eppTaskRaise(EPP_SDS_TASK, $id, trim((string)$a['REMARKS']), $empCode) === null) {
            apiResponse(false, "The \"" . EPP_SDS_TASK . "\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_STOCK_DESTRUCT SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id", $b);
        $msg = "Destruction {$id} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppSdsLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("destructAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
