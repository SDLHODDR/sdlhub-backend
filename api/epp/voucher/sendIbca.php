<?php
/*
 * Voucher > IBCA Payable / Receivable (old sendAuthIbca / sendAuthRcv, see ibcaCommon.php): sends
 * an IBCA with lines for authorization: raises its task ("ibca_pay" / "ibca_rcp", no approver
 * named, as before) and sets it awaiting authorization (CONFIRMED T). Authorized and posted in
 * the old EPP.
 * Request:  POST { kind, tranId }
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
    if ($ib['STATUS'] === 'T') {
        apiResponse(false, "IBCA {$ib['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    if ((int)$ib['LINES'] === 0) {
        apiResponse(false, "Please add the IBCA's details before sending it.", null, 422);
    }
    $b = [':p_id' => $ib['TRAN_ID']];
    if (eppTaskExec("UPDATE {$k['table']} SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') = 'N'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "IBCA {$ib['TRAN_ID']} was just sent or changed by someone else. Please reload the page.", null, 409);
    }
    if (eppTaskRaise($k['task'], $ib['TRAN_ID'], "{$ib['SITE_FROM']} To {$ib['SITE_TO']}", $empCode) === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for {$k['title']} isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();

    apiResponse(true, "{$k['title']} {$ib['TRAN_ID']} sent for authorization.", eppIbcaPage($kind, $ctx, 'edit', $ib['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendIbca", "Unable to send the IBCA for authorization.");
}
