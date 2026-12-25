<?php
/*
 * Payment > Direct Payment (old payment_exp_sv.php delData, see dpCommon.php): removes a line with
 * its tax and custom-field rows, and sets the payment's amount / tax / net.
 * Request:  POST { tranId, id }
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
    $lineId = trim((string)($data['id'] ?? ''));
    if (!preg_match('/^\d+$/', $lineId)) {
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    $b = [':p_id' => $lineId, ':p_tran' => $dp['TRAN_ID']];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TAX_ON = :p_id AND TRAN_ID = :p_tran", $b);
    eppTaskExec("DELETE FROM BCS_PAYMENT_EXP_UDF WHERE EXPDET_ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran", $b);
    if (eppTaskExec("DELETE FROM BCS_PAYMENT_EXP_DET WHERE ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    eppDpChanged($dp, $empCode);
    eppTsCommit();
    apiResponse(true, "Line removed.", eppDpPage($ctx, 'edit', $dp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteDirectPaymentLine", "Unable to remove the line.");
}
