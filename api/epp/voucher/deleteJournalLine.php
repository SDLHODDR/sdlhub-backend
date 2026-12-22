<?php
/*
 * Voucher > Journal Voucher (old journal_sv.php deleteData, see journalCommon.php): removes a
 * line of a voucher, and sets the voucher's Dr / Cr.
 * Request:  POST { tranId, id }
 * Response: the page (getJournal.php ?id=).
 */

require_once __DIR__ . "/journalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppJvAccess($empCode, true);
    $ctx = eppVchContext();
    $tranId = eppItemText($data['tranId'] ?? '');
    $jv = eppJvLockForChange($tranId, $ctx, $empCode);
    $b = [':p_id' => trim((string)($data['id'] ?? '')), ':p_tran' => $jv['TRAN_ID']];
    if (eppTaskExec("DELETE FROM BCS_JOURNAL_DET WHERE ID = :p_id AND TRAN_ID = :p_tran", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    eppJvTotals($jv['TRAN_ID'], eppAcBy($empCode));
    eppTsCommit();

    apiResponse(true, "Line removed.", eppJvPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteJournalLine", "Unable to remove the line.");
}
