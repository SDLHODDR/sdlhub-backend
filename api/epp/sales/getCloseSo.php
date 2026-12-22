<?php
/*
 * SO Close.
 *   GET                     { canEdit, date, customers }            (date: the order date, as the old page)
 *   GET ?rows=1[&cust=]     { canEdit, date, customers, rows }      (Get Data: the open orders with their chains)
 */

require_once __DIR__ . "/closeSoCommon.php";

try {
    $access = eppCsoAccess($empCode);
    $site = eppPoSite();
    $date = eppCsoDefaultDate();
    $cust = mb_strtoupper(trim((string)($_GET['cust'] ?? '')));
    $out = ['canEdit' => $access === 'edit', 'date' => $date, 'customers' => eppCsoCustomers($site, $date)];
    if (($_GET['rows'] ?? '') === '1') {
        $out['rows'] = eppCsoRows($site, $date, $cust);
    }
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getCloseSo: " . $e->getMessage());
    apiResponse(false, "Unable to load the sale orders. Please try again.", null, 500);
}
