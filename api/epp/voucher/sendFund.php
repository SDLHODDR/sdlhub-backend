<?php
/*
 * Voucher > Fund Transfer (old fund_transfer_sv.php sendAuthFund, see fundCommon.php): sends a
 * transfer for authorization: raises its "fund_tran" task and sets it awaiting authorization
 * (STATUS T). Authorized (and posted) in the old EPP.
 * Request:  POST { tranId }
 * Response: the page (getFund.php ?id=).
 */

require_once __DIR__ . "/fundCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppFtAccess($empCode, true);
    $ctx = eppVchContext();
    $ft = eppFtMustEdit(eppFtRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    if ($ft['STATUS'] === 'T') {
        apiResponse(false, "Transfer {$ft['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    $b = [':p_id' => $ft['TRAN_ID']];
    if (eppTaskExec("UPDATE BCS_FUND_TRANSFER SET STATUS = 'T' WHERE TRAN_ID = :p_id AND NVL(STATUS, 'N') = 'N'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "Transfer {$ft['TRAN_ID']} was just sent or changed by someone else. Please reload the page.", null, 409);
    }
    if (eppTaskRaise(EPP_FT_TASK, $ft['TRAN_ID'], "{$ft['BANK_FROM']} - {$ft['BANK_TO']}", $empCode) === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for fund transfers isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();

    apiResponse(true, "Fund transfer {$ft['TRAN_ID']} sent for authorization.", eppFtPage($ctx, 'edit', $ft['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendFund", "Unable to send the transfer for authorization.");
}
