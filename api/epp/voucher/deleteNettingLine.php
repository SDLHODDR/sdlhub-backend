<?php
/*
 * Voucher > Netting of Journal Voucher (old journal_knowking_sv.php del_gl, see
 * nettingCommon.php): removes a line (a General Ledger line, or an item of a side).
 * Request:  POST { tranId, id (the line's ID) }
 * Response: the page (getNetting.php ?id=).
 */

require_once __DIR__ . "/nettingCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNjAccess($empCode, true);
    $ctx = eppVchContext();
    $jv = eppNjLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode);
    $b = [':p_tran' => $jv['TRAN_ID'], ':p_id' => preg_replace('/\D/', '', (string)($data['id'] ?? ''))];
    if (eppTaskExec("DELETE FROM BCS_JOURNAL_ADJ WHERE TRAN_ID = :p_tran AND ID = TO_NUMBER(:p_id)", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    eppNjRetotal($jv['TRAN_ID'], eppAcBy($empCode));
    eppTsCommit();
    apiResponse(true, "Line removed.", eppNjPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteNettingLine", "Unable to remove the line.");
}
