<?php
/*
 * Close Work Order: the orders that can be closed.
 * Request:  GET                 { canEdit, newDate, minDate, maxDate }
 *           GET ?date=YYYY-MM-DD  { ..., date, orders: [{ workOrder, ordDate, orderType, bomCode, itemCode, itemName }] }
 */

require_once __DIR__ . "/closeWoCommon.php";

try {
    $access = eppCwoAccess($empCode);
    $site = eppAdiSite();
    [, $fr, $to] = eppAdiYear();
    $out = ['canEdit' => $access === 'edit', 'newDate' => eppAdiNewDate(), 'minDate' => $fr, 'maxDate' => $to];
    if (isset($_GET['date'])) {
        $out['date'] = eppCwoDate($_GET['date']);
        $out['orders'] = eppCwoOrders($site, $fr, $out['date']);
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getCloseWo: " . $e->getMessage());
    apiResponse(false, "Unable to load the work orders. Please try again.", null, 500);
}
