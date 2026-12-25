<?php
/*
 * Payment > Misc Debit / Credit Note (old misc_drcr_sv.php delDrCrDet, see mnCommon.php):
 * removes a line and sets the note's amount from the rest.
 * Request:  POST { kind, tranId, id }
 * Response: the page (getMiscNote.php ?id=).
 */

require_once __DIR__ . "/mnCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = eppMnKind($data['kind'] ?? '');
    eppMnAccess($kind, $empCode, true);
    $ctx = eppVchContext();
    $mn = eppMnMustEdit($kind, eppMnRow($kind, eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    $lineId = trim((string)($data['id'] ?? ''));
    if (!preg_match('/^\d+$/', $lineId)) {
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    $b = [':p_id' => $lineId, ':p_tran' => $mn['TRAN_ID']];
    if (eppTaskExec("DELETE FROM BCS_MISC_DRCR_RCPDET WHERE ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    eppMnChanged($kind, $mn, $empCode);
    eppTsCommit();
    apiResponse(true, "Line removed.", eppMnPage($kind, $ctx, 'edit', $mn['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteMiscNoteLine", "Unable to remove the line.");
}
