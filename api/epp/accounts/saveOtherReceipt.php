<?php
/*
 * Accounts > Receipt > Other Receipt: save, Add Details, delete a line, Send For Authorization.
 * Request:  POST { action: "save", id ('' = new), date, type, code, mode, bank, partyBank, refNo, anal, remarks }
 *           POST { action: "line", id, acct, cctr, amount, remarks }
 *           POST { action: "deleteLine", id, lineId }
 *           POST { action: "send", id }
 * Response: as getOtherReceipt.php ?id=
 */

require_once __DIR__ . "/otherReceiptCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItemAccess($empCode, EPP_ORC_PROC, EPP_ORC_SCREEN, null, true);
    $ctx = eppVchContext();
    $action = trim((string)($data['action'] ?? ''));
    $id = trim((string)($data['id'] ?? ''));
    $orc = null;
    if ($id !== '') {
        $lock = [':p_id' => $id, ':p_site' => $ctx['site'], ':p_tt' => EPP_ORC_TYPE];
        if (eppTaskExec("UPDATE BCS_MISC_RECEIPT SET CONFIRMED = CONFIRMED WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND TRAN_TYPE = :p_tt", $lock) !== 1) {
            eppRcpFail("Other receipt {$id} wasn't found at your site.", [], 404);
        }
        $orc = eppMrcRow($id, $ctx['site'], EPP_ORC_TYPE);
    }
    if ($action === 'save') {
        $id = eppOrcSave($orc, $data, $ctx, $empCode);
        $message = $orc ? "Receipt {$id} saved." : "Receipt {$id} added.";
    } elseif ($orc && $action === 'line') {
        eppOrcAddLine($orc, $data);
        $message = "Detail added.";
    } elseif ($orc && $action === 'deleteLine') {
        eppOrcDeleteLine($orc, trim((string)($data['lineId'] ?? '')));
        $message = "Detail deleted.";
    } elseif ($orc && $action === 'send') {
        eppOrcSend($orc, $empCode);
        $message = "Receipt {$id} sent for authorization.";
    } else {
        eppRcpFail("Invalid request.");
    }
    eppTsCommit();
    apiResponse(true, $message, eppOrcLoad($ctx, eppMrcRow($id, $ctx['site'], EPP_ORC_TYPE), true));
} catch (Throwable $e) {
    eppAcFail($e, "saveOtherReceipt", "Unable to save the other receipt. Please try again.");
}
