<?php
/*
 * Retail Sales: the lot popup of one line (old sales_order_retail_lot.php).
 * Request:  GET ?id=<BCS_SO_ONLINE.ID>
 * Response: { line: {id, tranNo, custName, state, itemCode, descr, qty, canPick}, lots: [{lotNo, balance, qty, rate, mfgDate, expDate}] }
 */

require_once __DIR__ . "/retailCommon.php";

try {
    eppRtlAccess($empCode);
    $site = eppPoSite();
    $out = eppRtlLots(trim((string)($_GET['id'] ?? '')), $site, eppRtlDate());
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getRetailLots: " . $e->getMessage());
    apiResponse(false, "Unable to load the lots. Please try again.", null, 500);
}
