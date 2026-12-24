<?php
/*
 * Voucher > Bulk Voucher (see bulkCommon.php).
 * Request:  GET                 { context, access, vouchers, types, groups, accounts }
 *           GET ?id=<ID>        the same with voucher { id, date, type, ..., employees, editable, canConfirm }, cctrsCr, cctrsDr
 *           GET ?acct=<code>    { cctrs }   an account's cost centres
 */

require_once __DIR__ . "/bulkCommon.php";

try {
    $access = eppBvAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['acct'])) {
        apiResponse(true, "", ['cctrs' => eppObAcctCctrs(eppItemText($_GET['acct']))]);
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $page = eppBvPage($ctx, $access, $id);
    if ($id !== '' && !$page['voucher']) {
        apiResponse(false, "Bulk voucher {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getBulkVoucher", "Unable to load the bulk vouchers.");
}
