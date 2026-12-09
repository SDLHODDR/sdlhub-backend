<?php
/*
 * Close PO: the open orders to close, or one order's lines.
 * Request:  GET ?date=YYYY-MM-DD   -> { today, orders: [{poNo, date, suppCode, suppName, currency, ordAmt, dlvAmt, lines, amdNo}] }
 *           GET ?po=<PURC_ORDER>   -> [{itemCode, descr, quantity, dlvQty, tolerance, unit, rate, taxAmt, total}]
 *   amdNo: an amendment in progress (the order can't be closed until it is finished)
 */

require_once __DIR__ . "/poCloseCommon.php";

try {
    eppPclAccess($empCode);
    $site = eppPoSite();
    $po = mb_strtoupper(trim((string)($_GET['po'] ?? '')));
    if ($po !== '') {
        $own = multiRec(
            "SELECT 1 AS OK FROM BCS_PURCHASE_ORDER P WHERE P.PURC_ORDER = :p_po AND " . EPP_PCL_OPEN,
            [':p_po' => $po, ':p_site' => $site, ':p_emp' => $empCode]
        );
        if (!$own) {
            apiResponse(false, "Purchase order {$po} isn't one of your open orders for this company.", null, 404);
        }
        apiResponse(true, "OK", eppPclLines($po, $site));
    }
    $date = eppPoDate($_GET['date'] ?? '') ?: date('Y-m-d');
    apiResponse(true, "OK", ['today' => date('Y-m-d'), 'date' => $date, 'orders' => eppPclOrders($site, $empCode, $date)]);
} catch (Throwable $e) {
    error_log("getPoClose: " . $e->getMessage());
    apiResponse(false, "Unable to load the purchase orders. Please try again.", null, 500);
}
