<?php
/*
 * Voucher > Netting Off JV - Ac (see nettingAcCommon.php): removes a line of a voucher, and sets
 * the voucher's Dr / Cr.
 * Request:  POST { tranId, id }
 * Response: the page (getNettingAc.php ?id=).
 */

require_once __DIR__ . "/nettingAcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNaAccess($empCode, true);
    $ctx = eppVchContext();
    $jv = eppNaLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode);
    $b = [':p_id' => trim((string)($data['id'] ?? '')), ':p_tran' => $jv['TRAN_ID']];
    if (eppTaskExec("DELETE FROM BCS_JOURNAL_DET WHERE ID = :p_id AND TRAN_ID = :p_tran", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    eppJvTotals($jv['TRAN_ID'], eppAcBy($empCode));
    eppTsCommit();

    apiResponse(true, "Line removed.", eppNaPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteNettingAcLine", "Unable to remove the line.");
}
