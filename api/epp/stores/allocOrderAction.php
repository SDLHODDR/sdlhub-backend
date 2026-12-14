<?php
/*
 * Allocation Order: actions on a New order.
 * Request:  POST { action: "deleteLine", id, lineId }   deletes a line (and the employee's address with their last line)
 *           POST { action: "send", id }                 Send For Authorization: needs lines; unless a gift, every item
 *                                                       must be in SFM's item master; raises the "item_issue" task
 * Response: the order, as getAllocOrder.php's { order, lines, issues, sfm }
 */

require_once __DIR__ . "/allocOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAloAccess($empCode, true);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $o = eppAloEditable($id, $site);

    if ($action === 'deleteLine') {
        eppAloLock($id);
        $lineId = trim((string)($data['lineId'] ?? ''));
        $row = multiRec(
            "SELECT EMP_CODE FROM BCS_ITEM_ORDER_DET WHERE ID = TO_NUMBER(:p_l) AND ORDER_ID = TO_NUMBER(:p_id)",
            [':p_l' => ctype_digit($lineId) ? $lineId : '0', ':p_id' => $id]
        );
        if (!$row) {
            apiResponse(false, "This line isn't in the order any more.", eppAloLoad($id), 409);
        }
        $emp = trim((string)$row[0]['EMP_CODE']);
        $b = [':p_l' => $lineId, ':p_id' => $id];
        eppTaskExec("DELETE FROM BCS_ITEM_ISSUE_DET WHERE ORDER_DET_ID = TO_NUMBER(:p_l) AND ISSUE_ID IS NULL
                        AND EXISTS (SELECT 1 FROM BCS_ITEM_ORDER_DET D WHERE D.ID = TO_NUMBER(:p_l) AND D.ORDER_ID = TO_NUMBER(:p_id))", $b);
        $b = [':p_l' => $lineId, ':p_id' => $id];
        eppTaskExec("DELETE FROM BCS_ITEM_ORDER_DET WHERE ID = TO_NUMBER(:p_l) AND ORDER_ID = TO_NUMBER(:p_id)", $b);
        $left = multiRec(
            "SELECT COUNT(*) AS N FROM BCS_ITEM_ORDER_DET WHERE ORDER_ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp",
            [':p_id' => $id, ':p_emp' => $emp]
        );
        if ((int)($left[0]['N'] ?? 0) === 0) {
            $b = [':p_id' => $id, ':p_emp' => $emp];
            eppTaskExec("DELETE FROM BCS_ITEM_ORDER_ADDR WHERE ORDER_ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp", $b);
        }
        $msg = "Line deleted.";
    } elseif ($action === 'send') {
        eppAloLock($id);
        $lines = eppAloRawLines($id);
        if (!$lines) {
            apiResponse(false, "Please add the order's items first.", null, 400);
        }
        if ($o['GIFT'] !== 'Y') {
            $codes = array_map(fn($l) => trim((string)$l['ITEM_CODE']), $lines);
            $found = eppAloSfmItems($codes);
            if ($found === null) {
                apiResponse(false, "SFM (TeamSDL) couldn't be reached to check the items. Please try again.", null, 502);
            }
            $missing = array_values(array_filter(array_unique($codes), fn($c) => !isset($found[$c])));
            if ($missing) {
                apiResponse(false, "These items aren't in SFM's item master: " . implode(', ', $missing)
                    . ". Please have them added in SFM, or delete their lines.", eppAloLoad($id), 400);
            }
        }
        if (eppTaskRaise(EPP_ALO_TASK, $id, trim((string)$o['REMARKS']), $empCode) === null) {
            apiResponse(false, "The \"" . EPP_ALO_TASK . "\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_ITEM_ORDER SET STATUS = 'T' WHERE ID = TO_NUMBER(:p_id)", $b);
        $msg = "Allocation order {$id} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppAloLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("allocOrderAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
