<?php
/*
 * Payment > Direct Payment (old payment_exp_sv.php sendAuth, see dpCommon.php): raises the
 * "direct_pay" task for the approver of the site, bank and net amount ('E-PAY') and sets the
 * payment awaiting authorization (CONFIRMED T). Authorized (and posted) in the old EPP.
 * Request:  POST { tranId }
 * Response: the page (getDirectPayment.php ?id=).
 */

require_once __DIR__ . "/dpCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppDpAccess($empCode, true);
    $ctx = eppVchContext();
    $dp = eppDpMustEdit(eppDpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    if ($dp['STATE'] === 'T') {
        apiResponse(false, "Payment {$dp['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    $lines = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_PAYMENT_EXP_DET WHERE TRAN_ID = :p_id", [':p_id' => $dp['TRAN_ID']])[0]['N'] ?? 0);
    if ($lines === 0) {
        apiResponse(false, "Please add the payment's lines first.", null, 400);
    }
    if ((float)$dp['NET'] <= 0) {
        apiResponse(false, "The payment's net amount must be more than zero. Please check its lines.", null, 400);
    }

    $b = [':p_id' => $dp['TRAN_ID']];
    if (eppTaskExec("UPDATE BCS_PAYMENT_EXP SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') = 'N'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "Payment {$dp['TRAN_ID']} was just sent or changed by someone else. Please reload the page.", null, 409);
    }
    $approver = eppPayApprover(EPP_DP_SER, $ctx['site'], (string)$dp['BANK'], $dp['NET'], $empCode);
    $desc = $dp['CODE'] . ' - ' . ($dp['TYPE'] === 'O' ? 'Other' : eppPayPartyName($dp['TYPE'], $dp['CODE'], (string)$dp['PARTY']));
    if ($dp['TYPE'] === 'E') {
        $desc = eppPayPartyName($dp['TYPE'], $dp['CODE'], (string)$dp['PARTY']); // employees by name only
    }
    $taskId = eppTaskRaise(EPP_DP_TASK, $dp['TRAN_ID'], $desc, $empCode, $approver === '' ? null : $approver);
    if ($taskId === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for direct payments isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();
    apiResponse(true, "Payment {$dp['TRAN_ID']} sent for authorization.", eppDpPage($ctx, 'edit', $dp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendDirectPayment", "Unable to send the payment for authorization.");
}
