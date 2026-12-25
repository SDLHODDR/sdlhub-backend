<?php
/*
 * Payment > Payment Voucher (old misc_payment_sv.php sendAuth, see mpCommon.php): raises the
 * "misc_pay" task for the approver of the site, bank and net amount ('M-PAY') and sets the
 * payment awaiting authorization (STATUS T). Authorized (and posted) in the old EPP.
 * Request:  POST { tranId }
 * Response: the page (getPayment.php ?id=).
 */

require_once __DIR__ . "/mpCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMpAccess($empCode, true);
    $ctx = eppVchContext();
    $mp = eppMpMustEdit(eppMpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    if ($mp['STATE'] === 'T') {
        apiResponse(false, "Payment {$mp['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    $lines = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_MISC_PAYMENT_DET WHERE TRAN_ID = :p_id", [':p_id' => $mp['TRAN_ID']])[0]['N'] ?? 0);
    if ($lines === 0) {
        apiResponse(false, "Please add the payment's details first.", null, 400);
    }
    if ((float)$mp['NET'] <= 0) {
        apiResponse(false, "The payment's total amount must be more than zero. Please check its details.", null, 400);
    }

    $b = [':p_id' => $mp['TRAN_ID']];
    if (eppTaskExec("UPDATE BCS_MISC_PAYMENT SET STATUS = 'T' WHERE TRAN_ID = :p_id AND NVL(STATUS, 'N') = 'N' AND NVL(CONFIRMED, 'N') <> 'Y'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "Payment {$mp['TRAN_ID']} was just sent or changed by someone else. Please reload the page.", null, 409);
    }
    $approver = eppPayApprover('M-PAY', $ctx['site'], (string)$mp['BANK'], $mp['NET'], $empCode);
    $taskId = eppTaskRaise(EPP_MP_TASK, $mp['TRAN_ID'], eppPayPartyName($mp['TYPE'], $mp['CODE'], (string)$mp['PARTY']), $empCode,
        $approver === '' ? null : $approver);
    if ($taskId === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for payments isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();
    apiResponse(true, "Payment {$mp['TRAN_ID']} sent for authorization.", eppMpPage($ctx, 'edit', $mp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendPayment", "Unable to send the payment for authorization.");
}
