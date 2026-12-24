<?php
/*
 * Voucher > Bank Reconciliation (see bankRecoCommon.php).
 * Request:  GET                               { context, access, banks, types }
 *           GET ?bank=&from=&to=&type=        the same with list { rows, total, more }
 */

require_once __DIR__ . "/bankRecoCommon.php";

try {
    $access = eppBrAccess($empCode);
    $ctx = eppVchContext();
    if (!isset($_GET['bank'])) {
        apiResponse(true, "", eppBrPage($ctx, $access));
    }
    $errors = [];
    $filter = eppBrFilter($errors, $_GET, $ctx);
    eppTsErrors($errors);
    apiResponse(true, "", eppBrPage($ctx, $access, $filter));
} catch (Throwable $e) {
    eppAcFail($e, "getBankReco", "Unable to load the bank entries.");
}
