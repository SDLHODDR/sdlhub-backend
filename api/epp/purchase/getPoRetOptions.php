<?php
/*
 * Purchase Return pickers.
 * Request:  GET ?kind=grns&po=<PURC_ORDER>        -> [{value, label, date}]
 *           GET ?kind=stock&item=<ITEM_CODE>      -> { stock } (approved location; '' when it couldn't be read)
 *           GET ?kind=month&month=YYYY-MM         -> [{ tranId, date, poNo, grnNo, supplier, remarks, amount, taxAmt, total, qc, status, statusText }]
 */

require_once __DIR__ . "/pretCommon.php";

try {
    eppPrtAccess($empCode, true);
    $site = eppPoSite();
    $kind = trim((string)($_GET['kind'] ?? ''));
    if ($kind === 'grns') {
        apiResponse(true, "OK", eppPrtGrns(mb_strtoupper(trim((string)($_GET['po'] ?? ''))), $site));
    }
    if ($kind === 'stock') {
        $item = mb_strtoupper(trim((string)($_GET['item'] ?? '')));
        apiResponse(true, "OK", ['stock' => $item === '' ? '' : (eppPrtStock($item, $site) ?? '')]);
    }
    if ($kind === 'month') {
        $m = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppPrtMonth($site, $m));
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getPoRetOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
