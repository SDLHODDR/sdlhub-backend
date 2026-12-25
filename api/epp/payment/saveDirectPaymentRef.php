<?php
/*
 * Payment > Direct Payment (old payment_exp_sv.php saveRefNo, see dpCommon.php): Change Cheque No
 * of an authorized cheque / electronic payment: its reference no and remark.
 * Request:  POST { tranId, refNo, remarks }
 * Response: the page (getDirectPayment.php ?id=).
 */

require_once __DIR__ . "/dpCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppDpAccess($empCode, true);
    $ctx = eppVchContext();
    $dp = eppDpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']);
    if (!$dp) {
        apiResponse(false, "This payment isn't there any more. Please reload the page.", null, 404);
    }
    if ($dp['STATE'] !== 'Y' || !in_array($dp['PAY_MODE'], ['E', 'Q'], true)) {
        apiResponse(false, "Only an authorized cheque or electronic payment's cheque no can be changed.", null, 409);
    }
    $in = eppPayRefInput($data);
    $b = [':p_ref' => $in['refNo'], ':p_rem' => $in['remarks'] === '' ? null : $in['remarks'], ':p_id' => $dp['TRAN_ID']];
    eppTaskExec("UPDATE BCS_PAYMENT_EXP SET REF_NO = :p_ref, REMARKS = :p_rem WHERE TRAN_ID = :p_id AND CONFIRMED = 'Y'", $b);
    eppTsCommit();
    apiResponse(true, "Cheque no of payment {$dp['TRAN_ID']} changed.", eppDpPage($ctx, 'edit', $dp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveDirectPaymentRef", "Unable to change the cheque no.");
}
