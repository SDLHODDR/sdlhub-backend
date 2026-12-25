<?php
/*
 * Payment > Payment Dishonor / Cancel (see pcCommon.php).
 * Request:  GET                      { context, access, cancels, payments, revTypes }
 *           GET ?id=<TRAN_ID>        the same with cancel {..., payment, lines}
 *           GET ?payment=<TRAN_ID>   { payment, lines }   picking a payment for a new one
 */

require_once __DIR__ . "/pcCommon.php";

try {
    $access = eppPcAccess($empCode);
    $ctx = eppVchContext();

    if (isset($_GET['payment'])) {
        $pay = eppPcPayment(eppItemText($_GET['payment']), $ctx['site']);
        if (!$pay || !$pay['confirmed']) {
            apiResponse(false, "This payment isn't an authorized payment of {$ctx['site']}.", null, 404);
        }
        apiResponse(true, "", ['payment' => $pay, 'lines' => eppPcLines($pay['id'], '')]);
    }

    $id = eppItemText($_GET['id'] ?? '');
    $page = eppPcPage($ctx, $access, $id);
    if ($id !== '' && !$page['cancel']) {
        apiResponse(false, "{$id} isn't one of {$ctx['site']}'s payment dishonors / cancels.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getPayCancel", "Unable to load the payment dishonors / cancels.");
}
