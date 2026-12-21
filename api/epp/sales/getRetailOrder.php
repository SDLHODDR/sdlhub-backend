<?php
/*
 * Retail Sales Order (old retail_order.php).
 * Request:  GET                       -> { canEdit, site, date, items, states, kinds, taxEnv, pending }
 *           GET ?kind=lots&item=<code> -> [{ lotNo, tp }]  (the item's batches at FRSH with their 1GMRP trade price)
 */

require_once __DIR__ . "/retailCommon.php";

try {
    $access = eppRtoAccess($empCode);
    $site = eppPoSite();
    $date = eppRtlDate();
    if (($_GET['kind'] ?? '') === 'lots') {
        $out = eppRtoLots($site, trim((string)($_GET['item'] ?? '')), $date);
    } else {
        $out = [
            'canEdit' => $access === 'edit',
            'site'    => $site,
            'date'    => $date,
            'items'   => eppRtoItems($site),
            'states'  => EPP_RTO_STATES,
            'kinds'   => array_map(fn($k, $v) => ['value' => $k, 'label' => $v['label'], 'price' => $v['price']], array_keys(EPP_RTO_KINDS), EPP_RTO_KINDS),
            'taxEnv'  => EPP_RTL_TAX_ENV,
            'pending' => eppRtoPending($site),
        ];
    }
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getRetailOrder: " . $e->getMessage());
    apiResponse(false, "Unable to load the retail sales order. Please try again.", null, 500);
}
