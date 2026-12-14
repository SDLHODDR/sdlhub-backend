<?php
/*
 * Adjustment Issue / Receipt: actions on a New adjustment (type: I issue (default) / R receipt).
 * Request:  POST { action: "deleteLine", id, itemCode, lot, bin }   deletes a lot line
 *           POST { action: "send", id }                            Send For Authorization: needs lines; raises the task
 *                                                                   ("ai_conf" / "ar_conf"); an issue's stock is allocated
 * Response: the adjustment, as getAdjIssue.php's { adj, lines }
 */

require_once __DIR__ . "/adjIssueCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $type = eppAdiType($data['type'] ?? 'I');
    $t = EPP_ADJ_TYPES[$type];
    eppAdiAccess($empCode, true, $type);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $a = eppAdiEditable($id, $site, $type);

    if ($action === 'deleteLine') {
        eppAdiLock($id);
        $b = [
            ':p_id' => $id, ':p_item' => mb_strtoupper(trim((string)($data['itemCode'] ?? ''))),
            ':p_lot' => trim((string)($data['lot'] ?? '')), ':p_bin' => trim((string)($data['bin'] ?? '')) ?: 'NA',
        ];
        $n = eppTaskExec(
            "DELETE FROM BCS_ADJ_ISSU_RECP_DETAILS
              WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item AND LOT_NO = :p_lot AND NVL(BIN_NO, 'NA') = :p_bin",
            $b
        );
        if ($n < 1) {
            apiResponse(false, "This line isn't in the adjustment any more.", eppAdiLoad($id, $type), 409);
        }
        $msg = "Line deleted.";
    } elseif ($action === 'send') {
        eppAdiLock($id);
        if (!eppAdiRawLines($id)) {
            apiResponse(false, "Please add the adjustment's items first.", null, 400);
        }
        // As the old page: the task's description is the remark; then the stock is allocated.
        if (eppTaskRaise($t['task'], $id, trim((string)$a['REMARKS']), $empCode) === null) {
            apiResponse(false, "The \"{$t['task']}\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        if ($type === 'I') {
            eppAdiStock('alloc', $id, $site, (string)$a['DT_ISO']);
        }
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_ADJ_ISSUE_RECEIPT SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id", $b);
        $msg = "{$t['screen']} {$id} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppAdiLoad($id, $type));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("adjIssueAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
