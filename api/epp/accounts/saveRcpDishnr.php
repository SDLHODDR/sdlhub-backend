<?php
/*
 * Accounts > Receipt > Receipt Dishonour: save, Send For Authorization.
 * Request:  POST { action: "save", id ('' = new), date, receiptNo, remarks }
 *           POST { action: "send", id }
 * Response: as getRcpDishnr.php ?id=
 */

require_once __DIR__ . "/rcpDishnrCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItemAccess($empCode, EPP_RDH_PROC, EPP_RDH_SCREEN, null, true);
    $ctx = eppVchContext();
    $action = trim((string)($data['action'] ?? ''));
    $id = trim((string)($data['id'] ?? ''));
    $rdh = null;
    if ($id !== '') {
        $lock = [':p_id' => $id, ':p_site' => $ctx['site']];
        if (eppTaskExec("UPDATE BCS_RECEIPT_DISHNR SET CONFIRMED = CONFIRMED WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site", $lock) !== 1) {
            eppRcpFail("Dishonour {$id} wasn't found at your site.", [], 404);
        }
        $rdh = eppRdhRow($id, $ctx['site']);
    }
    if ($action === 'save') {
        $id = eppRdhSave($rdh, $data, $ctx, $empCode);
        $message = $rdh ? "Dishonour {$id} saved." : "Dishonour {$id} added.";
    } elseif ($rdh && $action === 'send') {
        eppRdhSend($rdh, $empCode);
        $message = "Dishonour {$id} sent for authorization.";
    } else {
        eppRcpFail("Invalid request.");
    }
    eppTsCommit();
    apiResponse(true, $message, eppRdhLoad($ctx, eppRdhRow($id, $ctx['site']), true));
} catch (Throwable $e) {
    eppAcFail($e, "saveRcpDishnr", "Unable to save the receipt dishonour. Please try again.");
}
