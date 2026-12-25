<?php
/*
 * Payment > Payment Voucher (old misc_payment_sv.php saveRefNo, see mpCommon.php): Change Cheque
 * No of an authorized cheque / electronic payment: its reference no and remark.
 * Request:  POST { tranId, refNo, remarks }
 * Response: the page (getPayment.php ?id=).
 */

require_once __DIR__ . "/mpCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMpAccess($empCode, true);
    $ctx = eppVchContext();
    $mp = eppMpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']);
    if (!$mp) {
        apiResponse(false, "This payment isn't there any more. Please reload the page.", null, 404);
    }
    if ($mp['STATE'] !== 'Y' || !in_array($mp['PAY_MODE'], ['E', 'Q'], true)) {
        apiResponse(false, "Only an authorized cheque or electronic payment's cheque no can be changed.", null, 409);
    }
    $in = eppPayRefInput($data);
    $b = [':p_ref' => $in['refNo'], ':p_rem' => $in['remarks'] === '' ? null : $in['remarks'], ':p_id' => $mp['TRAN_ID']];
    eppTaskExec("UPDATE BCS_MISC_PAYMENT SET REF_NO = :p_ref, REMARKS = :p_rem WHERE TRAN_ID = :p_id AND CONFIRMED = 'Y'", $b);
    eppTsCommit();
    apiResponse(true, "Cheque no of payment {$mp['TRAN_ID']} changed.", eppMpPage($ctx, 'edit', $mp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "savePaymentRef", "Unable to change the cheque no.");
}
