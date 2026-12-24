<?php
/*
 * Voucher > IBCA Payable / Receivable (old ibca_payable_sv.php deleteDataDet, see ibcaCommon.php):
 * removes one line, then the IBCA's amount is its lines' total.
 * Request:  POST { kind, tranId, id }   (id: the line's ID)
 * Response: the page (getIbca.php ?id=).
 */

require_once __DIR__ . "/ibcaCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = eppIbcaKind($data['kind'] ?? '');
    $k = eppIbcaCfg($kind);
    eppIbcaAccess($empCode, $kind, true);
    $ctx = eppVchContext();
    $ib = eppIbcaMustEdit(eppIbcaRow($kind, eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    $b = [':p_tran' => $ib['TRAN_ID'], ':p_id' => eppItemText($data['id'] ?? '')];
    if (eppTaskExec("DELETE FROM {$k['det']} WHERE TRAN_ID = :p_tran AND ID = TO_NUMBER(:p_id)", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    eppIbcaRetotal($kind, $ib['TRAN_ID']);
    eppIbcaChanged($kind, $ib, $empCode);
    eppTsCommit();

    apiResponse(true, "Line removed.", eppIbcaPage($kind, $ctx, 'edit', $ib['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteIbcaDet", "Unable to remove the line.");
}
