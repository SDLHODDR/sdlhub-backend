<?php
/*
 * Payment > Salary Payment (old payment_salary_sv.php sendAuth, see spCommon.php): raises the
 * "sal_pay" task ("SALARY VOUCHER DT: <date>", for anyone whose profile holds it, as the old
 * page) and sets the payment awaiting authorization (STATUS T). Authorized in the old EPP.
 * Request:  POST { tranId }
 * Response: the page (getSalaryPayment.php ?id=).
 */

require_once __DIR__ . "/spCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSpAccess($empCode, true);
    $ctx = eppVchContext();
    $sp = eppSpMustEdit(eppSpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    if ($sp['STATE'] === 'T') {
        apiResponse(false, "Salary payment {$sp['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    $lines = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_MISC_PAYMENT_DET WHERE TRAN_ID = :p_id", [':p_id' => $sp['TRAN_ID']])[0]['N'] ?? 0);
    if ($lines === 0) {
        apiResponse(false, "Please add the employees' bills first.", null, 400);
    }
    if ((float)$sp['NET'] <= 0) {
        apiResponse(false, "The payment's total amount must be more than zero. Please check its bills.", null, 400);
    }

    $b = [':p_id' => $sp['TRAN_ID']];
    if (eppTaskExec("UPDATE BCS_MISC_PAYMENT SET STATUS = 'T' WHERE TRAN_ID = :p_id AND NVL(STATUS, 'N') = 'N' AND NVL(CONFIRMED, 'N') <> 'Y'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "Salary payment {$sp['TRAN_ID']} was just sent or changed by someone else. Please reload the page.", null, 409);
    }
    $taskId = eppTaskRaise(EPP_SP_TASK, $sp['TRAN_ID'], 'SALARY VOUCHER DT: ' . date('d-M-Y', strtotime($sp['TRAN_DATE'])), $empCode);
    if ($taskId === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for salary payments isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();
    apiResponse(true, "Salary payment {$sp['TRAN_ID']} sent for authorization.", eppSpPage($ctx, 'edit', $sp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendSalaryPayment", "Unable to send the salary payment for authorization.");
}
