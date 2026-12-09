<?php
/*
 * PO Amendment actions on a New amendment:
 *   POST { action: "deleteLine", amd, id }   a line (with its tax rows)
 *   POST { action: "send", amd }             Send For Authorization (task "po_amnd"); needs lines
 * Response: as getPoAmendment.php's { amendment, lines, orderLines }
 */

require_once __DIR__ . "/poAmdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPamAccess($empCode, true);
    $site = eppPoSite();
    $action = (string)($data['action'] ?? '');
    $amdNo = mb_strtoupper(trim((string)($data['amd'] ?? '')));
    $a = eppPamEditable($amdNo, $site);
    eppPamLock($amdNo);

    if ($action === 'deleteLine') {
        $id = trim((string)($data['id'] ?? ''));
        $det = ctype_digit($id) ? (multiRec(
            "SELECT ITEM_CODE FROM BCS_PO_AMND_DETAILS WHERE ID = TO_NUMBER(:p_id) AND AMD_NO = :p_amd",
            [':p_id' => $id, ':p_amd' => $amdNo]
        )[0] ?? null) : null;
        if (!$det) {
            apiResponse(false, "This line is no longer on the amendment.", null, 409);
        }
        $item = trim((string)$det['ITEM_CODE']);
        $tb = [':p_amd' => $amdNo, ':p_item' => $item];
        eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_amd AND ITEM_CODE = :p_item", $tb);
        $db = [':p_id' => $id];
        eppTaskExec("DELETE FROM BCS_PO_AMND_DETAILS WHERE ID = TO_NUMBER(:p_id)", $db);
        $msg = "Item {$item} deleted.";
    } elseif ($action === 'send') {
        $n = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_PO_AMND_DETAILS WHERE AMD_NO = :p_amd", [':p_amd' => $amdNo])[0]['N'] ?? 0);
        if ($n < 1) {
            apiResponse(false, "Please add the items to change first.", null, 400);
        }
        $desc = trim((string)$a['PURC_ORDER']) . ' - ' . trim((string)$a['SUPP_NAME']);
        if (eppTaskRaise(EPP_PAM_TASK, $amdNo, $desc, $empCode) === null) {
            apiResponse(false, "The \"po_amnd\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_amd' => $amdNo];
        eppTaskExec("UPDATE BCS_PO_AMND SET STATUS = 'T' WHERE AMD_NO = :p_amd", $b);
        $msg = "Amendment {$amdNo} sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    $loaded = eppPamLoad($amdNo);
    $loaded['orderLines'] = $action === 'send' ? [] : eppPamOrderLines(trim((string)$a['PURC_ORDER']));
    apiResponse(true, $msg, $loaded);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("poAmdAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
