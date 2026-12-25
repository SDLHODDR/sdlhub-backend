<?php
/*
 * Payment > Payment Voucher (old misc_payment_sv.php delVouchDet, see mpCommon.php): removes one
 * item from the payment and works out the net amount.
 * Request:  POST { tranId, id (the detail row's ID) }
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
    $lineId = trim((string)($data['id'] ?? ''));
    $b = [':p_id' => $lineId, ':p_tran' => $mp['TRAN_ID']];
    if (!preg_match('/^\d+$/', $lineId) || eppTaskExec("DELETE FROM BCS_MISC_PAYMENT_DET WHERE ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This item isn't on the payment any more. Please reload the page.", null, 404);
    }
    eppMpChanged($mp, $empCode);
    eppTsCommit();
    apiResponse(true, "Item removed.", eppMpPage($ctx, 'edit', $mp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deletePaymentItem", "Unable to remove the item.");
}
