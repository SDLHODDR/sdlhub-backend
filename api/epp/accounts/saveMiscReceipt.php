<?php
/*
 * Accounts > Receipt > Misc Receipt: save, adjustments, Send For Authorization.
 * Request:  POST { action: "save", id ('' = new), date, type, code, mode, bank, acct, cctr, partyBank, refNo, anal,
 *                  amount, remarks }
 *           POST { action: "adjust", id, advances: { <payable TRAN_ID>: amount }, rnd, rndAcct }   (the ticked ones)
 *           POST { action: "send", id }
 * Response: as getMiscReceipt.php ?id=
 */

require_once __DIR__ . "/miscReceiptCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItemAccess($empCode, EPP_MRC_PROC, EPP_MRC_SCREEN, null, true);
    $ctx = eppVchContext();
    $action = trim((string)($data['action'] ?? ''));
    $id = trim((string)($data['id'] ?? ''));
    $mrc = null;
    if ($id !== '') {
        $lock = [':p_id' => $id, ':p_site' => $ctx['site']];
        if (eppTaskExec("UPDATE BCS_MISC_RECEIPT SET CONFIRMED = CONFIRMED WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND TRAN_TYPE = 'RCP'", $lock) !== 1) {
            eppRcpFail("Misc receipt {$id} wasn't found at your site.", [], 404);
        }
        $mrc = eppMrcRow($id, $ctx['site']);
    }
    if ($action === 'save') {
        $id = eppMrcSave($mrc, $data, $ctx, $empCode);
        $message = $mrc ? "Receipt {$id} saved." : "Receipt {$id} added.";
    } elseif ($mrc && $action === 'adjust') {
        $none = [];
        eppTaskExec("LOCK TABLE BCS_MISC_RCPDET IN EXCLUSIVE MODE", $none);
        eppMrcSaveAdjust(
            $mrc,
            is_array($data['advances'] ?? null) ? $data['advances'] : [],
            trim((string)($data['rnd'] ?? '')),
            trim((string)($data['rndAcct'] ?? '')),
            $ctx
        );
        $message = "Adjustments saved.";
    } elseif ($mrc && $action === 'send') {
        eppMrcSend($mrc, $empCode);
        $message = "Receipt {$id} sent for authorization.";
    } else {
        eppRcpFail("Invalid request.");
    }
    eppTsCommit();
    apiResponse(true, $message, eppMrcLoad($ctx, eppMrcRow($id, $ctx['site']), true));
} catch (Throwable $e) {
    eppAcFail($e, "saveMiscReceipt", "Unable to save the misc receipt. Please try again.");
}
